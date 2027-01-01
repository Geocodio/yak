<?php

namespace App\Services\Threads;

use App\DataTransferObjects\SandboxReference;
use App\Enums\QueuePauseReason;
use App\Enums\RunnerState;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Events\TurnFailed;
use App\Jobs\AfterTurn\CollectTurnArtifactsJob;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\ClaudeAccounts\AccountConcurrency;
use App\Services\Projects\ProjectFiles;
use App\Services\Projects\ProjectSandbox;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\Notes\ThreadNotes;
use App\Services\Walkthroughs\WalkthroughTurn;
use Closure;
use Throwable;

/**
 * Ends a turn exactly once and announces the end. Only the call that wins the
 * conditional transition releases the thread lock and the account slot.
 */
class TurnFinisher
{
    public function __construct(
        private readonly AccountConcurrency $concurrency,
        private readonly SessionFileSync $sessions,
        private readonly ThreadArtifacts $artifacts,
    ) {}

    /**
     * @param  list<object>  $events
     * @param  list<TurnState>  $from  states the turn may be ended from
     */
    public function finish(Thread $thread, TaskRun $run, TurnState $to, array &$events, array $from = [TurnState::Running]): bool
    {
        $was = $run->refresh()->getAttribute('turn_state');

        $finishedAt = now();
        $agentStartedAt = $run->agent_started_at;

        $changed = TaskRun::query()
            ->whereKey($run->id)
            ->whereIn('turn_state', $from)
            ->update([
                'turn_state' => $to,
                'finished_at' => $finishedAt,
                'total_ms' => $agentStartedAt === null ? 0 : (int) $agentStartedAt->diffInMilliseconds($finishedAt, true),
                'num_turns' => (int) $run->getAttribute('assistant_turns'),
            ]);

        if ($changed !== 1) {
            return false;
        }

        $run->refresh();

        if ($to !== TurnState::Completed) {
            app(ThreadComments::class)->returnUndelivered($run);
        }

        app(ThreadNotes::class)->settleAtTurnEnd($run, $to);

        // Nothing of an ended turn is still waiting to be read: what Claude started is done, the rest is cancelled or goes back to the queue.
        app(ThreadTurns::class)->cancelMessages($run);

        // A failure that blocked the thread leaves the queue unpaused: the block holds it and lifts it when it clears.
        if (in_array($to, [TurnState::Failed, TurnState::StoppedByGuard], true) && $thread->blocked_reason === null) {
            app(ThreadQueue::class)->pauseLocked($thread, QueuePauseReason::Failed, null);
        }

        app(ThreadLiveQuestions::class)->settleAtTurnEnd($run, $to);
        $account = $run->claudeAccount;
        $wasRunning = $was === TurnState::Running;

        // A turn can hold a slot before it runs, while its sandbox wakes. A turn that never got a slot holds none.
        if ($account !== null && ($run->account_slot_held_at !== null || ! in_array($was, [TurnState::Pending, TurnState::WaitingForAccount], true))) {
            $this->concurrency->release($account, $run);
        }

        $thread->forceFill([
            'lock_holder' => ThreadLockHolder::None,
            'lock_turn_id' => null,
            'last_activity_at' => now(),
        ] + match (true) {
            ! $wasRunning => [],
            // A turn that waited for Claude had no runner, so the next turn starts one.
            ($run->claude_wait['retryAt'] ?? null) !== null => ['runner_state' => RunnerState::None, 'runner_restart_at' => null],
            default => ['runner_state' => RunnerState::Idle],
        }
            // A sandbox that ran with a raised memory limit starts again at the normal limit the next time it wakes.
            + (in_array('raised', array_column($run->oom_events ?? [], 'action'), true) ? ['needs_sandbox_restart' => true] : []));

        $events[] = $to === TurnState::Completed ? new TurnCompleted($run) : new TurnFailed($run);

        // However a recording ends, even when no finisher runs, the checks it kept do not stay on the thread.
        $events[] = fn () => $this->isolated(fn () => app(WalkthroughTurn::class)->clearSteps($thread->refresh(), $run));

        if ($wasRunning) {
            $events[] = function () use ($thread, $run, $to): void {
                // One process drives all threads, and a server that hangs would hold it up for minutes.
                if ($thread->sandboxServer() !== SandboxReference::LOCAL) {
                    // The job that finishes the turn copies its files first, so the two do not wait for each other.
                    if ($run->refresh()->completion_dispatched_at === null) {
                        CollectTurnArtifactsJob::queueFor($thread, $run);
                    }

                    // It reads only the database, so it does not wait for the server.
                    $this->isolated(fn () => app(ProjectSandbox::class)->recordReads($thread, $run));

                    return;
                }

                $this->isolated(fn () => $this->sessions->syncFromSandbox($thread));
                $this->isolated(fn () => $this->artifacts->collect($thread, $run));
                $this->isolated(fn () => app(ProjectFiles::class)->followThread($thread));
                $this->isolated(fn () => app(ProjectSandbox::class)->recordReads($thread, $run));

                if ($to === TurnState::Completed) {
                    $this->isolated(fn () => $this->artifacts->openPullRequestIfRequested($thread, $run));
                }
            };
        }

        return true;
    }

    /**
     * Fires events after the commit. A turn end is marked emitted only once its
     * event went out, so a crash in between re-dispatches it from the driver's
     * tick; a closure is follow-up work that must not break the dispatch.
     *
     * @param  list<object>  $events
     */
    public function dispatch(array $events): void
    {
        foreach ($events as $event) {
            if ($event instanceof Closure) {
                $this->isolated($event);

                continue;
            }

            event($event);

            if ($event instanceof TurnCompleted || $event instanceof TurnFailed) {
                TaskRun::query()->whereKey($event->run->id)->whereNull('completion_event_emitted_at')->update(['completion_event_emitted_at' => now()]);
            }
        }
    }

    /**
     * @param  Closure(): void  $step
     */
    private function isolated(Closure $step): void
    {
        try {
            $step();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
