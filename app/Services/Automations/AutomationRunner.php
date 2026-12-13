<?php

namespace App\Services\Automations;

use App\DataTransferObjects\TurnSpeaker;
use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\TaskMode;
use App\Enums\ThreadSource;
use App\Enums\ThreadTitleSource;
use App\Enums\ThreadVisibility;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Connection;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadAccountUnavailable;
use App\Services\Threads\ThreadStarter;
use App\Services\Threads\ThreadTurns;
use App\Support\UntrustedFence;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Starts one run of an automation: a thread for the person who turned it on, or a message in the
 * open thread of the same problem. It never starts while the last run works or the day limit is used.
 */
class AutomationRunner
{
    /** A run that has not ended after this many hours no longer blocks the next one. */
    private const STUCK_AFTER_HOURS = 6;

    public function __construct(
        private readonly ThreadStarter $starter,
        private readonly ThreadTurns $turns,
        private readonly QueuedMessageRunner $queue,
        private readonly ThreadAccess $access,
        private readonly ClaudeAccountResolver $resolver,
        private readonly AutomationOutcomes $outcomes,
        private readonly ConnectionSensitivity $sensitivity,
    ) {}

    /**
     * @param  string|null  $payload  text that came from outside; it reaches the agent fenced as data
     * @param  string|null  $incidentKey  what makes two runs the same problem: the `key` of a call, or the incident of a check
     */
    public function start(Automation $automation, AutomationRunReason $reason, ?string $payload = null, ?string $incidentKey = null, ?float $reading = null, ?string $checkText = null): AutomationRun
    {
        [$run, $continued] = DB::transaction(function () use ($automation, $reason, $payload, $incidentKey, $reading): array {
            $locked = Automation::query()->lockForUpdate()->findOrFail($automation->id);
            $skipped = $this->skipReason($locked, $reason);
            $run = $locked->runs()->create([
                'reason' => $reason,
                'state' => $skipped === null ? AutomationRunState::Waiting : AutomationRunState::Skipped,
                'headline' => $skipped,
                'reading' => $reading,
                'payload' => $payload === null ? null : mb_substr($payload, 0, 16384),
                'incident_key' => $incidentKey,
                'started_at' => now(),
                'finished_at' => $skipped === null ? null : now(),
            ]);

            return [$run, $skipped === null ? $this->openThreadOfSameProblem($locked, $reason, $incidentKey) : null];
        });

        if ($run->state === AutomationRunState::Skipped) {
            return $run;
        }

        $automation->refresh();
        $creator = User::query()->find($automation->created_by_user_id);

        if ($creator === null) {
            return $this->outcomes->pauseWithoutRun($automation, $run, 'The person who turned it on is no longer here.');
        }

        $text = view('prompts.automations.run', [
            'name' => $automation->name,
            'prompt' => $automation->prompt,
            'isContinuation' => $continued !== null,
            'payload' => $payload === null ? null : UntrustedFence::wrap($payload),
            'reading' => $reading,
            'checkText' => $checkText,
            'allowedWrites' => $automation->allowed_writes,
        ])->render();

        $sensitive = $this->sensitiveConnectionOfCheck($automation);
        $turnsBefore = $continued === null ? 0 : (int) TaskRun::query()->where('thread_id', $continued->id)->max('id');

        try {
            $thread = $continued !== null && $this->continueIn($continued, $creator, $run, $text, $sensitive)
                ? $continued
                : $this->startThread($automation, $creator, $run, $text, $sensitive);
        } catch (ThreadAccountUnavailable $exception) {
            return $this->outcomes->failed($run, $exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);

            return $this->outcomes->failed($run, 'Yak could not start the run.');
        }

        $run->forceFill(['thread_id' => $thread->id, 'state' => AutomationRunState::Running, 'after_turn_id' => $thread === $continued ? $turnsBefore : 0])->save();
        $thread->forceFill(['automation_run_id' => $run->id])->save();

        return $run;
    }

    private function skipReason(Automation $automation, AutomationRunReason $reason): ?string
    {
        if (! $automation->is_active && $reason !== AutomationRunReason::Manual) {
            return 'The automation is off.';
        }

        $isWorking = $automation->runs()
            ->whereIn('state', [AutomationRunState::Waiting, AutomationRunState::Running])
            ->where('started_at', '>', now()->subHours(self::STUCK_AFTER_HOURS))
            ->exists();

        if ($isWorking) {
            return 'The last run is still working.';
        }

        $today = $automation->runs()->whereNotNull('thread_id')->where('created_at', '>', now()->subDay())->count();

        return $today >= $automation->daily_limit ? "The limit of {$automation->daily_limit} runs a day is used." : null;
    }

    private function openThreadOfSameProblem(Automation $automation, AutomationRunReason $reason, ?string $incidentKey): ?Thread
    {
        $previous = $automation->runs()->where('state', AutomationRunState::Result)->whereNotNull('thread_id')->latest('id')->first();

        if ($previous === null || ($reason === AutomationRunReason::Call && ($incidentKey === null || $previous->incident_key !== $incidentKey))) {
            return null;
        }

        $thread = $previous->thread;

        return $thread?->isOpen() ? $thread : null;
    }

    /**
     * The connection a check reads when it holds sensitive data: the number it reads must not reach people who may not use it.
     */
    private function sensitiveConnectionOfCheck(Automation $automation): ?Connection
    {
        $connection = $automation->check === null ? null : Connection::query()->whereKey($automation->check['connectionId'] ?? 0)->first();

        return $connection?->is_sensitive ? $connection : null;
    }

    /**
     * Sends the run into the open thread as Yak's own request for the person the automation acts for. It starts at once
     * or waits for the turn that runs. Returns false when the thread can take it in neither way, so it gets its own.
     */
    private function continueIn(Thread $thread, User $creator, AutomationRun $run, string $text, ?Connection $sensitive): bool
    {
        if (! $this->access->canDrive($creator, $thread) || ! $thread->hasRepository()) {
            return false;
        }

        if ($sensitive !== null && ($thread->visibility !== ThreadVisibility::Private || $this->sensitivity->guard($thread, $sensitive, $creator) !== null)) {
            return false;
        }

        try {
            $request = $this->turns->steer($thread, $text, null, null, source: PendingSteeringMessage::AUTOMATION_SOURCE, sendKey: $run->sendKey(), isQueueOnly: true, author: TurnSpeaker::person($creator));

            if ($this->queue->startNext($thread, ignoresPause: true, requestId: $request->id) !== null || ThreadTurns::activeTurn($thread) !== null) {
                return true;
            }

            $request->withdraw();

            return false;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    private function startThread(Automation $automation, User $creator, AutomationRun $run, string $text, ?Connection $sensitive): Thread
    {
        $repository = $automation->repository ?? Repository::workspace()->slug;
        $resolved = $this->resolver->forNewThread($creator, $repository, $automation->claude_account_id, $automation->model, $automation->effort);
        $isPersonal = $resolved->account !== null && ! $resolved->account->isSystem();

        $thread = $this->starter->start(
            $creator,
            $repository,
            TaskMode::Research,
            $text,
            $resolved->account?->id,
            $resolved->model,
            sendKey: $run->sendKey(),
            effort: $resolved->effort,
            source: ThreadSource::Automation,
            visibility: $isPersonal || $sensitive !== null ? ThreadVisibility::Private : ThreadVisibility::Team,
            automationRunId: $run->id,
        );

        if ($sensitive !== null) {
            $this->sensitivity->guard($thread, $sensitive, $creator);
        }

        $thread->forceFill(['title' => $automation->name, 'title_source' => ThreadTitleSource::Typed])->save();

        return $thread;
    }
}
