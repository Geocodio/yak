<?php

namespace App\Services\Automations;

use App\Enums\AutomationRunState;
use App\Enums\ThreadCloseReason;
use App\Http\Resources\ThreadQuestionData;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\Events\ThreadEventSource;
use App\Services\Threads\ThreadCloser;
use App\Services\Threads\ThreadFamilyWork;

/**
 * What a run came to: nothing to report, a result, or a failure. Failures in a row, as many as its guardrail says, pause the automation.
 */
class AutomationOutcomes
{
    public function __construct(
        private readonly AutomationNotice $notice,
        private readonly ThreadCloser $closer,
        private readonly ThreadFamilyWork $familyWork,
        private readonly AutomationMemory $memory,
    ) {}

    /**
     * The agent ended its run with `finish_run`. Only a run that works can end; a repeat of the call changes nothing.
     */
    public function finish(AutomationRun $run, Thread $thread, string $outcome, ?string $headline): bool
    {
        if ($run->state !== AutomationRunState::Running) {
            return false;
        }

        $headline = trim((string) $headline);

        if ($outcome === 'result' || $outcome === 'finished') {
            $headline = $headline === '' ? ($outcome === 'finished' ? 'The work is done.' : 'Something came up.') : $headline;
            $run->forceFill(['state' => AutomationRunState::Result, 'headline' => $headline, 'finished_at' => now()])->save();
            $this->notice->tellResult($run, $thread, $headline);
            app(ThreadEventSource::class)->result($run, $thread, $headline);

            // The result is recorded and told first; the pause that follows says nothing more.
            if ($outcome === 'finished') {
                $this->pause($run->automation, $headline, isTold: false);
            }
        } else {
            $run->forceFill(['state' => AutomationRunState::Quiet, 'headline' => null, 'finished_at' => now()])->save();
        }

        return true;
    }

    /**
     * The turn ended. A quiet run closes its thread now that its sandbox is no longer in use, and a run that
     * ended without a report is told as a result, because a person has to look at it.
     */
    public function turnEnded(Thread $thread, TaskRun $turn): void
    {
        $run = $this->runOf($thread, $turn);

        if ($run === null) {
            return;
        }

        // First of all: the quiet close below destroys the sandbox that holds the memory.
        $this->memory->readBack($thread, $run);

        if ($run->refresh()->state === AutomationRunState::Running && $this->isAsking($thread)) {
            $this->asked($run, $thread);

            return;
        }

        if ($run->state === AutomationRunState::Running) {
            $this->finish($run, $thread, 'result', 'The run ended without a report.');
        }

        if ($run->refresh()->state === AutomationRunState::Quiet && $thread->isOpen() && $this->familyWork->reasonToStayOpen($thread) === null) {
            $this->closer->close($thread, ThreadCloseReason::AutomationQuiet->value);
        }
    }

    /**
     * @param  bool  $isContinued  Yak goes on in a new turn, which gets the saved memory, so the run stays open
     */
    public function turnFailed(Thread $thread, TaskRun $turn, bool $isRemoval = false, bool $isContinued = false): void
    {
        $run = $this->runOf($thread, $turn);

        if ($run === null) {
            return;
        }

        // What the agent wrote down before the turn failed is still its work.
        $this->memory->readBack($thread, $run);

        if ($isContinued) {
            return;
        }

        // Settled now, not once the sandbox is gone: without its turn the run would block the next ones.
        if ($isRemoval) {
            $this->threadGoesAway($thread);

            return;
        }

        if ($run->refresh()->state === AutomationRunState::Running) {
            $this->failed($run, 'The run failed.');
        }
    }

    /**
     * A turn of the run is about to start: it counts toward the run, it finds the memory in its sandbox, and an answer
     * to a question ends the waiting. The memory goes first, so that a sandbox that cannot take it leaves the run waiting.
     */
    public function turnStarting(Thread $thread, TaskRun $turn): void
    {
        $run = AutomationRun::query()->with('automation')->find($thread->automation_run_id);

        if ($run === null) {
            return;
        }

        $turn->forceFill(['automation_run_id' => $run->id])->save();
        $this->memory->seed($thread, $run);

        if ($run->asked_at !== null) {
            $run->forceFill(['asked_at' => null])->save();
        }
    }

    /**
     * The turn ended with a question for a person: the run waits for the answer, and its person is told at once.
     */
    private function asked(AutomationRun $run, Thread $thread): void
    {
        if ($run->asked_at !== null) {
            return;
        }

        $run->forceFill(['asked_at' => now()])->save();
        $this->notice->tellCreator($run->automation, 'is waiting for your answer. Open its thread to answer.', $thread);
    }

    private function isAsking(Thread $thread): bool
    {
        return filled($thread->open_questions) || ThreadQuestionData::for($thread) !== null;
    }

    /**
     * The thread of a run was closed or deleted before the run ended. That is no failure, so it never counts toward
     * pausing the automation. A run without a turn, which waits for an answer, is settled only once the sandbox is gone:
     * after a close that fails a person can still answer. A move took the run along.
     */
    public function threadGoesAway(Thread $thread): void
    {
        $run = $thread->automation_run_id === null
            ? null
            : AutomationRun::query()->whereKey($thread->automation_run_id)->where('thread_id', $thread->id)->whereNull('finished_at')->first();

        if ($run === null) {
            return;
        }

        if ($run->asked_at !== null || $this->isAsking($thread)) {
            $this->closedWithoutAnswer($run);

            return;
        }

        $run->forceFill(['state' => AutomationRunState::Skipped, 'headline' => 'Closed before it finished.', 'finished_at' => now()])->save();
    }

    /**
     * A person closed the thread of a run that waited for an answer. That is no failure: nobody wanted the work.
     */
    public function closedWithoutAnswer(AutomationRun $run): void
    {
        $run->forceFill(['state' => AutomationRunState::Skipped, 'headline' => 'Closed without an answer.', 'asked_at' => null, 'finished_at' => now()])->save();
    }

    public function failed(AutomationRun $run, string $sentence): AutomationRun
    {
        $run->forceFill(['state' => AutomationRunState::Failed, 'headline' => $sentence, 'finished_at' => now()])->save();
        $automation = $run->automation;
        $limit = (int) app(Guardrails::class)->for($automation)['failure_pause'];
        // Runs in other repositories are not in a row with this one: one failed tick across two repositories is one failure each.
        $last = $automation->runs()
            ->whereIn('state', [AutomationRunState::Failed, AutomationRunState::Result, AutomationRunState::Quiet])
            ->when($run->repository !== null, fn ($query) => $query->where('repository', $run->repository), fn ($query) => $query->whereNull('repository'))
            ->when($automation->resumed_at !== null, fn ($query) => $query->where('created_at', '>=', $automation->resumed_at))
            ->latest('id')->limit($limit)->get();

        if ($last->count() === $limit && $last->every(fn (AutomationRun $each): bool => $each->state === AutomationRunState::Failed)) {
            $this->pause($automation, match ($limit) {
                1 => 'A run failed.',
                2 => 'Two runs in a row failed.',
                default => "{$limit} runs in a row failed.",
            });
        }

        return $run;
    }

    /**
     * A person took the waiting message of the run out of the queue, so the run never works and the next one may start.
     */
    public function removed(AutomationRun $run, ?User $person): void
    {
        $run->forceFill(['state' => AutomationRunState::Skipped, 'headline' => $person === null ? 'Removed' : "Removed by {$person->name}", 'finished_at' => now()])->save();
    }

    public function pauseWithoutRun(Automation $automation, AutomationRun $run, string $reason): AutomationRun
    {
        $run->forceFill(['state' => AutomationRunState::Skipped, 'headline' => $reason, 'finished_at' => now()])->save();
        $this->pause($automation, $reason);

        return $run;
    }

    public function pause(Automation $automation, string $reason, bool $isTold = true): void
    {
        if (! $automation->is_active) {
            return;
        }

        $automation->forceFill(['is_active' => false, 'paused_reason' => $reason, 'next_run_at' => null])->save();

        if ($isTold) {
            $this->notice->tellCreator($automation, "paused. {$reason}");
        }
    }

    /**
     * The run of the thread, unless the turn came before the run began, or the run moved on to another thread with its
     * conversation: a turn that ends while the run still waits never settles it.
     */
    private function runOf(Thread $thread, TaskRun $turn): ?AutomationRun
    {
        $run = $thread->automation_run_id === null ? null : AutomationRun::query()->with('automation')->find($thread->automation_run_id);

        return $run !== null && in_array($run->thread_id, [null, $thread->id], true) && $run->hasBegunBy($turn) ? $run : null;
    }
}
