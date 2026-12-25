<?php

namespace App\Listeners;

use App\Enums\TaskMode;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Events\TurnFailed;
use App\Jobs\AfterTurn\FinishFollowUpTurnJob;
use App\Jobs\AfterTurn\FinishRepositoryTurnJob;
use App\Jobs\AfterTurn\FinishResearchFollowUpTurnJob;
use App\Jobs\AfterTurn\FinishResearchTurnJob;
use App\Jobs\AfterTurn\FinishRetryTurnJob;
use App\Jobs\AfterTurn\FinishRunYakTurnJob;
use App\Jobs\AfterTurn\FinishStoppedRecordingJob;
use App\Jobs\AfterTurn\FinishThreadTurnJob;
use App\Jobs\PrepareShellUserJob;
use App\Jobs\RetirePersonGhTokensJob;
use App\Models\TaskRun;
use App\Services\Push\LiveActivities\LiveActivities;
use App\Services\Stacks\StackProgress;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\ThreadAgents;
use App\Services\Threads\ThreadSandbox;
use App\Services\Walkthroughs\WalkthroughTurn;

/**
 * Queues the after-turn job for a turn that ended. A turn the runaway guard
 * stopped or a person interrupted is skipped, since nothing is pushed for it
 * (only a stopped recording has its fixes pushed), and so is a turn whose
 * work was already queued, so a repeated event does the work once. Review and
 * setup turns have no finisher. Claude's reply to a finished agent waits for
 * the last agent: while others still run, nothing is dispatched for it.
 */
class DispatchAfterTurnWork
{
    /** @var array<string, class-string<FinishThreadTurnJob>> */
    private const array FINISHERS = [
        'initial' => FinishRunYakTurnJob::class,
        'clarification' => FinishRunYakTurnJob::class,
        'follow_up' => FinishFollowUpTurnJob::class,
        'retry' => FinishRetryTurnJob::class,
        'research' => FinishResearchTurnJob::class,
        'repository_event' => FinishRepositoryTurnJob::class,
        'agent_follow_up' => FinishFollowUpTurnJob::class,
    ];

    public function handle(TurnCompleted|TurnFailed $event): void
    {
        $run = $event->run;
        $finisher = self::FINISHERS[$run->kind->value] ?? null;

        // However the turn ended, a GitHub token it carried for a person ends now; the job also covers a finisher that leaves early.
        if ($run->thread_id !== null) {
            rescue(fn () => RetirePersonGhTokensJob::dispatch($run->thread_id));
            // Files the agent made with an explicit mode become writable for people's shells again.
            rescue(fn () => PrepareShellUserJob::dispatch($run->thread_id));
        }

        // No work follows in a thread that goes away.
        if ($event instanceof TurnFailed && $event->isRemoval) {
            return;
        }

        // Claude's reply to one finished agent while others still run is not announced; the last reply is.
        if (ThreadAgents::isQuietTurn($run)) {
            // Remembered so the last agent's end can announce it if no later reply comes.
            TaskRun::query()->whereKey($run->id)->update(['quiet_unannounced_at' => now()]);
            app(QueuedMessageRunner::class)->afterTurn($run);

            return;
        }

        // This turn speaks for the quiet ones before it.
        if ($run->thread_id !== null) {
            TaskRun::query()->where('thread_id', $run->thread_id)->where('id', '<', $run->id)->whereNotNull('quiet_unannounced_at')->update(['quiet_unannounced_at' => null]);
        }

        if ($finisher === FinishFollowUpTurnJob::class && $run->task?->mode === TaskMode::Research) {
            $finisher = FinishResearchFollowUpTurnJob::class;
        }

        // A run without a finisher has no sandbox work to wait for, so its queued messages go out now.
        if ($finisher === null) {
            try {
                app(LiveActivities::class)->turnSettled($run);
            } catch (\Throwable $exception) {
                report($exception);
            }

            app(QueuedMessageRunner::class)->afterTurn($run);
            app(StackProgress::class)->check($run->thread_id);

            return;
        }

        // A turn that was stopped has no finisher to ask what its stack does next.
        if (in_array($run->turn_state, [TurnState::StoppedByGuard, TurnState::Interrupted], true)) {
            // Only jobs a held step parked go again here; the requests wait for the person.
            app(QueuedMessageRunner::class)->afterTurn($run);

            // The review loop stops with its fix turn, and the page says so at once.
            if ($run->thread !== null && ReviewLoop::isFixTurn($run)) {
                rescue(fn () => app(ReviewLoop::class)->afterTurn($run->thread, $run));
            }

            if (app(WalkthroughTurn::class)->isStoppedForGood($run)) {
                rescue(fn () => FinishStoppedRecordingJob::dispatch($run->id));
            }

            app(StackProgress::class)->check($run->thread_id);

            return;
        }

        $claimed = TaskRun::query()
            ->whereKey($run->id)
            ->whereNull('completion_dispatched_at')
            ->update(['completion_dispatched_at' => now(), 'saving_since' => $this->savesChanges($run) ? now() : null]);

        if ($claimed !== 1) {
            return;
        }

        $job = new $finisher($run->id);

        // The turn-end pause runs right after this listener, before a worker picks the job up; the hold keeps it off the sandbox the job pushes from.
        if ($run->thread !== null) {
            app(ThreadSandbox::class)->holdAwake($run->thread, $job->timeout);
        }

        try {
            dispatch($job);
        } catch (\Throwable $exception) {
            // The claim is given back so a later event queues the work instead of it being lost.
            TaskRun::query()->whereKey($run->id)->update(['completion_dispatched_at' => null, 'saving_since' => null]);

            if ($run->thread !== null) {
                app(ThreadSandbox::class)->releaseHold($run->thread);
            }

            throw $exception;
        }
    }

    /** Whether the finisher stores and pushes what the turn changed, which the thread page shows while it waits. */
    private function savesChanges(TaskRun $run): bool
    {
        $thread = $run->thread;

        return $run->turn_state === TurnState::Completed && $thread !== null && $thread->hasRepository() && ! $thread->isWorkspaceOnly() && $run->task?->answer_only !== true;
    }
}
