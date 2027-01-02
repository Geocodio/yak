<?php

namespace App\Services\Threads;

use App\DataTransferObjects\TaskStop;
use App\Enums\RunnerState;
use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Exceptions\SandboxServerUnreachable;
use App\Exceptions\ThreadActionRefused;
use App\Exceptions\TurnStuck;
use App\Jobs\RestartSandboxAfterOutOfMemoryJob;
use App\Models\ClaudeAccount;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Services\ClaudeAccounts\ClaudeApiError;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Threads\Holds\EndedAllowances;
use App\Services\Threads\Holds\SettingsBaseline;
use App\YakPromptBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Brings a thread's running turn back after its runner was lost: the runner is
 * restarted with the session resumed, messages that never started are re-sent
 * with their original uuids, and the turn's recorded cost is kept. Restarts
 * are capped per turn and back off exponentially.
 */
class RunnerRecovery
{
    /** The intent of a message Yak re-sends to a restarted runner; the conversation does not show it as a request. */
    public const INTENT = 'recovery';

    /** How long a turn waits before each new try while Claude's API does not answer. After the last one the turn fails. */
    private const array CLAUDE_WAIT_MINUTES = [5, 10, 20];

    private const OUT_OF_MEMORY_RESTART_SECONDS = 300;

    public const CONTINUATION_TEXT = 'Yak restarted while you were working. Continue the task from where you left off.';

    /** The runner error recorded when Yak's auth proxy refuses the sandbox's placeholder. */
    public const REFUSED_CREDENTIALS = "Yak's auth proxy refused the sandbox's Claude credentials";

    /** The cause of a `claude_wait` that was no outage: Yak gave the session a new connection to Claude. */
    public const RECONNECTED = 'reconnected';

    /** The runner error recorded when a restart needs the default branch's settings file and GitHub does not answer. */
    public const NO_BASELINE = 'The settings could not be read from GitHub';

    /** The runner error recorded when the sandbox stopped in the middle of a turn and did not start again. */
    public const SANDBOX_STOPPED = 'The sandbox stopped and could not be started again';

    private const START_SERVICES_AGAIN = 'Because the sandbox restarted, start again any services or containers you need, for example with docker compose.';

    private const SANDBOX_STOPPED_TEXT = 'The sandbox stopped while you were working, which ended every process in it. Yak started it again and resumed your session. ' . self::START_SERVICES_AGAIN . ' Then continue the task from where you left off.';

    private const SILENT_SERVER_RETRY_SECONDS = 5;

    public function __construct(
        private readonly ThreadCommands $commands,
        private readonly TurnFinisher $finisher,
        private readonly SandboxMemory $memory,
        private readonly ThreadSandbox $sandbox,
        private readonly RunnerFailures $failures,
    ) {}

    /**
     * The caller holds the thread row lock and saves the thread afterwards.
     * Does nothing when no turn is running. Within the backoff the restart is
     * left for recoverDue().
     *
     * @param  list<object>  $events
     */
    public function recover(Thread $thread, array &$events = []): void
    {
        $run = ThreadTurns::runningTurn($thread);

        if ($run === null) {
            return;
        }

        if ($this->endIfRepositoryBecamePublic($thread, $run, $events)) {
            return;
        }

        $thread->forceFill(['runner_state' => RunnerState::None]);
        // The runner that held the agents is replaced, and a new one cannot report them.
        app(ThreadAgents::class)->failRunning($thread, $events);

        // The restart of the sandbox is under way outside this lock.
        if ($thread->oom_restart !== null) {
            return;
        }

        // Nothing can start there now, and that is no failure of the runner: the turn waits for the server.
        // A wait for Claude that is still running keeps its end.
        if (! app(SandboxServers::class)->isReachable($thread->sandboxServer())) {
            $claudeRetryAt = CarbonImmutable::parse($run->claude_wait['retryAt'] ?? 'now');
            $thread->forceFill(['runner_restart_at' => $claudeRetryAt->max(now()->addSeconds(self::SILENT_SERVER_RETRY_SECONDS))]);

            return;
        }

        // The runner did not break, so the restart after a wait for Claude neither needs nor uses one of the turn's restarts.
        $isAfterWait = ($run->claude_wait['retryAt'] ?? null) !== null;
        $isOverCap = ! $isAfterWait && (int) $run->getAttribute('restart_count') >= (int) config('yak.threads.runner_restart_cap');

        if ($isOverCap) {
            $kill = $this->memory->newOutOfMemoryKill($thread);

            if ($kill !== null) {
                $this->handleOutOfMemory($thread, $run, null, $kill, $events, mustStop: true);

                return;
            }

            $this->fail($thread, $run, $this->failures->describe($run), $events);

            return;
        }

        $dueAt = $thread->getAttribute('runner_restart_at');

        if ($dueAt !== null && CarbonImmutable::parse($dueAt)->isFuture()) {
            return;
        }

        $account = $run->claudeAccount ?? $thread->claudeAccount;

        if ($account === null) {
            return;
        }

        if ($isAfterWait) {
            // The wait was silent, and `yak:reap-orphaned-tasks` must count from the new start.
            $run->task?->touch();
            $run->forceFill(['claude_wait' => [...(array) $run->claude_wait, 'retryAt' => null]])->save();
            $events[] = fn () => ThreadPageRevision::bump($thread->id);
        }

        $kill = $this->memory->newOutOfMemoryKill($thread);

        if ($kill !== null) {
            $this->handleOutOfMemory($thread, $run, $account, $kill, $events);

            return;
        }

        // No runner can start in a sandbox that stopped as a whole, for example when its host restarted it.
        if ($this->sandbox->hasStopped($thread)) {
            $this->requestSandboxRestart($thread, ['memory_limit' => null, 'note' => self::SANDBOX_STOPPED_TEXT, 'occurrence' => 0, 'stopped' => true], $events);

            return;
        }

        $this->restartRunner($thread, $run, $account, null, $events, countsTowardCap: ! $isAfterWait);
    }

    /**
     * Only the decision is recorded under the thread lock. The restart takes a minute, so a job does it and takes the
     * lock again to start the runner; the marker keeps every other restart path away until then.
     *
     * @param  array{memory_limit: ?string, note: string, occurrence: int, stopped?: bool}  $restart
     * @param  list<object>  $events
     */
    private function requestSandboxRestart(Thread $thread, array $restart, array &$events): void
    {
        $thread->forceFill(['oom_restart' => $restart, 'runner_restart_at' => now()->addSeconds(self::OUT_OF_MEMORY_RESTART_SECONDS)]);
        $events[] = fn () => RestartSandboxAfterOutOfMemoryJob::dispatch($thread->id);
    }

    /**
     * Yak's auth proxy refused the runner's placeholder, so the runner can make no more calls. The first refusal of a
     * turn restarts the runner, which issues a fresh placeholder and tells Claude to carry on. Claude also refuses to
     * resume a session on an account of another organization, so after a switch the second refusal starts a new session.
     * Any other second refusal fails the turn: a fresh placeholder did not help, so more restarts would not either.
     *
     * @param  list<object>  $events
     */
    public function recoverFromRefusedCredentials(Thread $thread, array &$events = []): void
    {
        $run = ThreadTurns::runningTurn($thread);

        if ($run === null) {
            return;
        }

        $earlierRefusals = count(array_keys(array_column($run->runner_errors ?? [], 'error'), self::REFUSED_CREDENTIALS, true));
        $this->failures->record($run, self::REFUSED_CREDENTIALS);

        if ($earlierRefusals === 1 && $this->isFirstTurnOnAccount($run)) {
            $wasPending = $thread->fresh_session_pending;
            $thread->forceFill(['fresh_session_pending' => true]);
            $this->recover($thread, $events);

            // A turn that ended instead, such as at the restart cap, sent no copy: the next turn must not start without one.
            // A reset of the settings sets the same flag, and that one stays.
            if (ThreadTurns::runningTurn($thread) === null) {
                $thread->forceFill(['fresh_session_pending' => $wasPending]);

                return;
            }

            app(ThreadActions::class)->recordByYak($thread, 'account.started_over', $run->claudeAccount?->teamName());

            return;
        }

        if ($earlierRefusals > 0) {
            $this->commands->kill($thread);
            $this->fail($thread, $run, $this->failures->describe($run), $events);

            return;
        }

        if ($run->claude_wait === null) {
            $run->forceFill(['claude_wait' => ['cause' => self::RECONNECTED, 'since' => now()->toIso8601String(), 'waits' => 0, 'retryAt' => null]])->save();
        }

        $this->recover($thread, $events);
    }

    /**
     * The turn is open, but its runner says nothing and works on nothing, so nothing would ever end it. It counts as
     * lost: the runner is restarted, and past the restart cap the turn fails.
     *
     * @param  list<object>  $events
     */
    public function recoverSilent(Thread $thread, TaskRun $run, array &$events): void
    {
        $this->commands->kill($thread);
        // The silence counts from here, also for `yak:reap-orphaned-tasks`, so the new runner gets its time.
        $thread->forceFill(['last_activity_at' => now()]);
        $run->task?->touch();
        $events[] = fn () => report(new TurnStuck("Turn {$run->id} of thread {$thread->id} went silent with nothing at work, so Yak treats its runner as lost."));
        $this->recover($thread, $events);
    }

    /**
     * Whether Claude has not worked yet on this account since the thread left another one, so its session may belong to
     * another organization. A turn that Claude only refused also counts messages, so only a turn that ended well shows
     * that the account can open the session. An earlier turn without an account ran on one that was deleted.
     */
    private function isFirstTurnOnAccount(TaskRun $run): bool
    {
        $last = TaskRun::query()->where('thread_id', $run->thread_id)->where('id', '<', $run->id)->where('assistant_turns', '>', 0)->latest('id')->lazy(50)
            ->first(fn (TaskRun $earlier): bool => $earlier->claude_account_id !== $run->claude_account_id || ($earlier->turn_state === TurnState::Completed && ! $earlier->endedInError()));

        return $last !== null && $last->claude_account_id !== $run->claude_account_id;
    }

    /**
     * Claude's API did not answer, also not after the tries Claude Code makes by itself. The turn stays open without a
     * runner, and recoverDue() resumes its session after the wait. After the last wait the turn fails.
     *
     * @param  list<object>  $events
     */
    public function waitForClaude(Thread $thread, TaskRun $run, ClaudeApiError $error, array &$events): void
    {
        $this->commands->kill($thread);
        $wait = $run->claude_wait;
        $isSameOutage = $wait !== null && $wait['cause'] !== self::RECONNECTED;
        $since = $isSameOutage ? $wait['since'] : now()->toIso8601String();
        $waits = $isSameOutage ? $wait['waits'] : 0;
        $minutes = self::CLAUDE_WAIT_MINUTES[$waits] ?? null;

        if ($minutes === null) {
            $duration = self::minutes((int) CarbonImmutable::parse($since)->diffInMinutes(now(), true));
            $this->fail($thread, $run, [
                'category' => 'claude_unavailable',
                'summary' => "{$error->pastProblem()} for {$duration}, and Yak tried again {$waits} times. {$error->whoseFault()}",
                'detail' => is_string($run->last_result_event['result'] ?? null) ? $run->last_result_event['result'] : $error->problem(),
            ], $events);

            return;
        }

        // The turn keeps its place on the account during the wait, but no runner is left that needs the key.
        $this->commands->revokePlaceholder($thread);
        $retryAt = now()->addMinutes($minutes);
        $run->forceFill(['claude_wait' => ['cause' => $error->value, 'since' => $since, 'waits' => $waits + 1, 'retryAt' => $retryAt->toIso8601String()]])->save();
        $thread->forceFill(['runner_state' => RunnerState::None, 'runner_restart_at' => $retryAt]);
        app(ThreadAgents::class)->failRunning($thread, $events);
        $events[] = fn () => ThreadPageRevision::bump($thread->id);
    }

    /**
     * Claude writes again after a wait or a new connection: the thread says so once, where the pause was.
     *
     * @param  list<object>  $events
     */
    public function claudeIsBack(Thread $thread, TaskRun $run, array &$events): void
    {
        $wait = $run->claude_wait;

        if ($wait === null) {
            return;
        }

        $run->forceFill(['claude_wait' => null])->save();
        $payload = ['cause' => $wait['cause'], 'seconds' => (int) CarbonImmutable::parse($wait['since'])->diffInSeconds(now(), true)];
        $events[] = fn () => app(ThreadEventPublisher::class)->append($thread->id, 'claude.back', $payload);
    }

    /** Ends the wait of a turn now; the driver starts the runner at its next tick. False when nothing waits. */
    public function tryClaudeNow(Thread $thread): bool
    {
        return DB::transaction(function () use ($thread): bool {
            $locked = Thread::query()->lockForUpdate()->findOrFail($thread->id);
            $run = ThreadTurns::runningTurn($locked);

            $wait = $run?->claude_wait;

            // A second click finds the try already due.
            if ($run === null || ($wait['retryAt'] ?? null) === null || ! CarbonImmutable::parse($wait['retryAt'])->isFuture()) {
                return false;
            }

            // A try that a person asked for uses none of the automatic waits: when it fails too, the wait it cut short comes again.
            $run->forceFill(['claude_wait' => [...$wait, 'waits' => max(0, $wait['waits'] - 1), 'retryAt' => now()->toIso8601String()]])->save();
            $locked->forceFill(['runner_restart_at' => now()])->save();

            return true;
        });
    }

    private static function minutes(int $minutes): string
    {
        return $minutes === 1 ? '1 minute' : "{$minutes} minutes";
    }

    /**
     * The first out-of-memory kill of a turn restarts the sandbox, the second restarts it with a larger limit
     * when the host has room for one, and the third stops the turn. The runner restarts that follow do not
     * count toward the generic restart cap.
     *
     * @param  array{limitBytes: int, usedBytes: ?int, top: list<array{command: string, count: int, rssBytes: int}>}  $kill
     * @param  list<object>  $events
     */
    private function handleOutOfMemory(Thread $thread, TaskRun $run, ?ClaudeAccount $account, array $kill, array &$events, bool $mustStop = false): void
    {
        $history = $run->oom_events ?? [];
        $occurrence = count(array_filter($history, fn (array $event): bool => $event['action'] !== 'warned')) + 1;
        $biggerLimit = (string) config('yak.sandbox.oom_retry_memory_limit');
        $hadRoom = $occurrence === 2 && $this->memory->hostHasRoomFor($biggerLimit);

        $action = match (true) {
            $mustStop || $account === null => 'stopped',
            $occurrence === 1 => 'restarted',
            $hadRoom => 'raised',
            default => 'stopped',
        };

        $history[] = [
            'at' => now()->toDateTimeString(),
            'limitBytes' => $kill['limitBytes'],
            'usedBytes' => $kill['usedBytes'],
            'action' => $action,
            'raisedLimit' => $action === 'raised' ? $biggerLimit : null,
            'top' => $kill['top'],
        ];
        $run->forceFill(['oom_events' => $history])->save();

        if ($action === 'stopped') {
            $this->failOutOfMemory($thread, $run, $events);

            return;
        }

        $limit = SandboxMemory::gigabytes($kill['limitBytes']);
        $processes = $kill['top'] === [] ? '' : ' The processes holding the most memory were ' . SandboxMemory::describeTop($kill['top']) . '.';
        $note = $action === 'raised'
            ? "The sandbox ran out of memory again at its {$limit} limit and Claude Code was killed.{$processes} Yak restarted the sandbox with a larger limit of {$biggerLimit}, which ended every process left running, and resumed your session. "
            : "The sandbox ran out of memory at its {$limit} limit and Claude Code was killed.{$processes} Yak restarted the sandbox, which ended every process left running, and resumed your session. ";
        $note .= self::START_SERVICES_AGAIN . ' Stop the processes you start when you are done with them, and do not leave test runs, browsers or servers running in the background.';

        $this->requestSandboxRestart($thread, ['memory_limit' => $action === 'raised' ? $biggerLimit : null, 'note' => $note, 'occurrence' => $occurrence], $events);
    }

    /**
     * Finishes the restart that requestSandboxRestart recorded: restarts the sandbox outside any lock, then starts
     * the runner with the note. A restart that fails ends the turn with the out-of-memory stop, or is tried again up
     * to the restart cap when the sandbox had stopped by itself. Safe to call twice: the first call clears the marker.
     */
    public function finishOutOfMemoryRestart(int $threadId): void
    {
        $lock = Cache::lock("thread-oom-restart:{$threadId}", self::OUT_OF_MEMORY_RESTART_SECONDS);

        if (! $lock->get()) {
            return;
        }

        try {
            $thread = Thread::query()->find($threadId);
            $pending = $thread?->oom_restart;

            if ($thread === null || $pending === null) {
                return;
            }

            $restarted = false;

            try {
                app(SandboxServers::class)->assertReachable($thread->sandboxServer());
                $restarted = $this->sandbox->restart($thread, $pending['memory_limit']);
            } catch (SandboxServerUnreachable) {
                // The marker stays, so recoverDue() tries again, also when the server stopped answering half way.
                return;
            } catch (Throwable $exception) {
                report($exception);
            }

            $events = [];

            DB::transaction(function () use ($threadId, $pending, $restarted, &$events): void {
                $thread = Thread::query()->lockForUpdate()->find($threadId);

                if ($thread === null || $thread->oom_restart === null) {
                    return;
                }

                $thread->forceFill(['oom_restart' => null]);
                $run = ThreadTurns::runningTurn($thread);
                $account = $run === null ? null : ($run->claudeAccount ?? $thread->claudeAccount);
                $hadStopped = $pending['stopped'] ?? false;

                if ($run !== null && $this->endIfRepositoryBecamePublic($thread, $run, $events)) {
                    // Nothing restarts for a thread that lost its private access.
                } elseif ($run !== null && ($restarted && $account !== null)) {
                    $this->restartRunner($thread, $run, $account, $pending['note'], $events, countsTowardCap: $hadStopped);
                } elseif ($run !== null && $hadStopped) {
                    $this->failures->record($run, self::SANDBOX_STOPPED);
                    $this->backOff($thread, $run, countsTowardCap: true);
                } elseif ($run !== null) {
                    $this->failOutOfMemory($thread, $run, $events);
                }

                $thread->save();
            });

            $this->finisher->dispatch($events);
        } finally {
            $lock->release();
        }
    }

    /**
     * Ends the turn with the out-of-memory stop worded from the turn's recorded kills.
     *
     * @param  list<object>  $events
     */
    private function failOutOfMemory(Thread $thread, TaskRun $run, array &$events): void
    {
        $history = $run->oom_events ?? [];
        $outOfMemoryEvents = array_values(array_filter($history, fn (array $event): bool => $event['action'] !== 'warned'));
        $wasRaised = in_array('raised', array_column($history, 'action'), true);
        $stop = TaskStop::sandboxOutOfMemoryAgain($outOfMemoryEvents, count($outOfMemoryEvents) >= 2 ? (string) config('yak.sandbox.oom_retry_memory_limit') : null, $wasRaised);

        $this->fail($thread, $run, ['category' => 'sandbox_out_of_memory', 'summary' => $stop->summary, 'detail' => $stop->detail], $events, true);
    }

    /**
     * Ends the turn with the reason worded exactly, and has the next start of the sandbox begin from a restart.
     *
     * @param  array{category: string, summary: string, detail: string}  $failure
     * @param  list<object>  $events
     */
    private function fail(Thread $thread, TaskRun $run, array $failure, array &$events, bool $needsSandboxRestart = false): void
    {
        $run->forceFill(['runner_failure' => $failure])->save();

        if ($needsSandboxRestart) {
            $thread->forceFill(['needs_sandbox_restart' => true]);
        }

        $this->finisher->finish($thread, $run, TurnState::Failed, $events);
        $thread->forceFill(['runner_state' => RunnerState::None]);
    }

    /**
     * Ends the turn the way a stop ends it when the stored visibility of the thread's repo is public and the thread had private access, so no runner starts for it.
     *
     * @param  list<object>  $events
     */
    public function endIfRepositoryBecamePublic(Thread $thread, TaskRun $run, array &$events): bool
    {
        if (! $thread->repositoryBecamePublic()) {
            return false;
        }

        $this->commands->kill($thread);
        $this->finisher->finish($thread, $run, TurnState::Interrupted, $events, [TurnState::Running, ...ThreadTurns::WAITING_STATES]);
        $thread->forceFill(['runner_state' => RunnerState::None]);

        return true;
    }

    /**
     * @param  list<object>  $events
     */
    private function restartRunner(Thread $thread, TaskRun $run, ClaudeAccount $account, ?string $note, array &$events, bool $countsTowardCap): void
    {
        // A held step waits for a person, so nothing may reach Claude: the turn ends here, as one that was cut
        // short, and the answer starts the next.
        if (StepHold::gateClosedFor($thread->id)) {
            $this->commands->kill($thread);
            ThreadTurns::abandonStarted($run);
            $this->finisher->finish($thread, $run, TurnState::Interrupted, $events);
            // The finisher leaves the thread Idle, and its runner is gone: the next turn must start one.
            $thread->forceFill(['runner_state' => RunnerState::None]);
            // An answer that had not reached Claude went back to the queue, and after an interrupted turn nothing else
            // starts it: its card is folded, so nobody could answer again. Any other request stays behind the gate.
            $events[] = fn () => app(QueuedMessageRunner::class)->startNext($thread->refresh());

            return;
        }

        // A turn that a release without the settings check started has no baseline, and a runner refuses to work without
        // one. While GitHub does not answer, the restart waits and tries again like any other.
        if (SettingsBaseline::owner($thread)->settings_baseline === null) {
            try {
                app(SettingsBaseline::class)->ensure($thread);
            } catch (Throwable $exception) {
                report($exception);
                $this->failures->record($run, self::NO_BASELINE);
                $this->backOff($thread, $run, countsTowardCap: true);

                return;
            }
        }

        $messages = ThreadTurnMessage::query()->where('task_run_id', $run->id)->with('pendingSteeringMessage')->get();
        $promptUuid = (string) $run->getAttribute('prompt_uuid');
        $prompt = $messages->first(fn (ThreadTurnMessage $message): bool => $message->uuid === $promptUuid);
        $promptNeverStarted = $prompt !== null && in_array($prompt->state, [TurnMessageState::Sent, TurnMessageState::Queued], true);

        $startsOver = $thread->fresh_session_pending;

        if ($startsOver) {
            app(EndedAllowances::class)->endFor($thread);
        }

        $this->commands->kill($thread);
        $this->commands->startRunner($thread, $account, $startsOver ? null : $thread->activeSession()?->session_id, YakPromptBuilder::refreshThreadSystemPrompt($thread));

        // No runner started on a server that does not answer. The messages stay sent and a new session stays due, and the recovery that starts a runner sends them again.
        $isServerReachable = app(SandboxServers::class)->isReachable($thread->sandboxServer());
        $thread->forceFill(['fresh_session_pending' => $startsOver && ! $isServerReachable]);

        // A continuation that the lost runner never read is not sent again: this restart writes its own.
        $unreadContinuations = $messages->filter(fn (ThreadTurnMessage $message): bool => $message->intent === self::INTENT && in_array($message->state, [TurnMessageState::Sent, TurnMessageState::Queued], true));

        $messages
            ->filter(fn (ThreadTurnMessage $message): bool => $message->state === TurnMessageState::Started)
            ->merge($unreadContinuations)
            ->each(fn (ThreadTurnMessage $message): bool => $message->forceFill(['state' => TurnMessageState::Cancelled])->save());

        foreach ($messages as $message) {
            $steer = $message->pendingSteeringMessage;

            if ($isServerReachable && $message->kind === TurnMessageKind::Steer && in_array($message->state, [TurnMessageState::Sent, TurnMessageState::Queued], true) && $steer !== null) {
                $this->commands->steer($thread, $message->uuid, SteeringText::for($thread, $steer));
            }
        }

        ThreadTurns::abandonStarted($run, array_values($unreadContinuations->pluck('uuid')->all()));

        $resendsPrompt = $promptNeverStarted && in_array($note, [null, self::SANDBOX_STOPPED_TEXT], true);
        $text = match (true) {
            $startsOver => ConversationCopy::before($run),
            $resendsPrompt => (string) $run->getAttribute('prompt'),
            default => $note ?? self::CONTINUATION_TEXT,
        };

        // Claude has not seen the files of a request that it reads for the first time in this session.
        if ($isServerReachable && ($startsOver || $resendsPrompt)) {
            $text = app(ThreadTurns::class)->withAttachments($thread, $run, $text);
        }

        if ($resendsPrompt) {
            $this->commands->turn($thread, $promptUuid, $text);
        } else {
            ThreadTurns::trackUuid($run, $this->sendContinuation($thread, $run, $text));
        }

        $this->backOff($thread, $run, $countsTowardCap);
    }

    private function backOff(Thread $thread, TaskRun $run, bool $countsTowardCap): void
    {
        if ($countsTowardCap) {
            $restartCount = (int) $run->getAttribute('restart_count') + 1;
            $run->forceFill(['restart_count' => $restartCount])->save();
            $thread->forceFill(['runner_restart_at' => now()->addSeconds(2 ** $restartCount)]);
        } else {
            $thread->forceFill(['runner_restart_at' => now()->addSeconds(2)]);
        }
    }

    /**
     * Tells Claude to carry on with the turn. Returns the message's uuid, which the caller adds to the turn's tracker.
     */
    public function sendContinuation(Thread $thread, TaskRun $run, string $text = self::CONTINUATION_TEXT): string
    {
        if ($thread->repositoryBecamePublic()) {
            throw ThreadActionRefused::repositoryBecamePublic($thread->repo);
        }

        $uuid = (string) Str::uuid();

        $this->commands->turn($thread, $uuid, $text);
        ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => $uuid, 'kind' => TurnMessageKind::Prompt, 'state' => TurnMessageState::Sent, 'intent' => self::INTENT]);

        return $uuid;
    }

    /**
     * Restarts runners whose recovery waited for its backoff, and runners that never confirmed their
     * start within the start timeout, whose exit the driver may never see.
     */
    public function recoverDue(): void
    {
        Thread::query()
            ->where(fn (Builder $query) => $query
                ->where('runner_state', RunnerState::None->value)
                ->whereNotNull('runner_restart_at')
                ->where('runner_restart_at', '<=', now()))
            ->orWhere(fn (Builder $query) => $query
                ->whereNotNull('oom_restart')
                ->where('runner_restart_at', '<=', now()))
            ->orWhere(fn (Builder $query) => $query
                ->where('runner_state', RunnerState::Starting->value)
                ->where(fn (Builder $started) => $started->whereNull('runner_started_at')->orWhere('runner_started_at', '<=', $this->startDeadline())))
            ->pluck('id')
            ->each(function (int $threadId): void {
                try {
                    $events = [];

                    DB::transaction(function () use ($threadId, &$events): void {
                        $thread = Thread::query()->lockForUpdate()->find($threadId);

                        if ($thread !== null && $this->startTimedOut($thread)) {
                            $thread->forceFill(['runner_state' => RunnerState::None]);
                            $this->commands->revokePlaceholder($thread);
                            $events[] = fn () => report(new TurnStuck("The runner of thread {$threadId} never said it started, so Yak treats it as lost."));
                        }

                        // A restart job that never finished is queued again.
                        if ($thread !== null && $thread->oom_restart !== null) {
                            $thread->forceFill(['runner_restart_at' => now()->addSeconds(self::OUT_OF_MEMORY_RESTART_SECONDS)])->save();
                            $events[] = fn () => RestartSandboxAfterOutOfMemoryJob::dispatch($threadId);

                            return;
                        }

                        if ($thread === null || $thread->runner_state !== RunnerState::None) {
                            return;
                        }

                        $this->recover($thread, $events);
                        $thread->save();
                    });

                    $this->finisher->dispatch($events);
                } catch (Throwable $exception) {
                    report($exception);
                }
            });
    }

    private function startDeadline(): CarbonImmutable
    {
        return CarbonImmutable::now()->subSeconds((int) config('yak.threads.runner_start_timeout_seconds'));
    }

    private function startTimedOut(Thread $thread): bool
    {
        return $thread->runner_state === RunnerState::Starting
            && ($thread->runner_started_at === null || $thread->runner_started_at->lessThanOrEqualTo($this->startDeadline()))
            // A silent server cannot pass on what the runner said.
            && app(SandboxServers::class)->isReachable($thread->sandboxServer());
    }
}
