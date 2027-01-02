<?php

namespace App\Services\Threads;

use App\Agents\StreamEventHandler;
use App\DataTransferObjects\StreamEntry;
use App\DataTransferObjects\TurnTrackerChange;
use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\RunnerState;
use App\Enums\TaskRunKind;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadSessionKind;
use App\Enums\ThreadStatus;
use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Events\RunnerExited;
use App\Events\ThreadActivity;
use App\Events\TurnCompleted;
use App\Events\TurnFailed;
use App\Events\TurnStarted;
use App\Jobs\CollectSharedFileJob;
use App\Jobs\Threads\ContinueSwitchedThreadJob;
use App\Jobs\Threads\InspectSettingsStopJob;
use App\Models\PendingSteeringMessage;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadAgent;
use App\Models\ThreadSession;
use App\Models\ThreadTurnMessage;
use App\Services\ClaudeAccounts\AccountConcurrency;
use App\Services\ClaudeAccounts\AccountFailure;
use App\Services\ClaudeAccounts\AccountFailureKind;
use App\Services\ClaudeAccounts\UsageLimitNotice;
use App\Services\ClaudeAccounts\UsageReadings;
use App\Services\Sandboxes\LostServers;
use App\Services\Sandboxes\SandboxServers;
use App\Services\TaskLogger;
use App\Services\Teleport\ThreadOwnership;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\Holds\SettingsBaseline;
use App\Services\Threads\Holds\StepHolds;
use App\Services\Threads\PullRequests\ConflictFixes;
use App\Services\Threads\Repos\ThreadsAwaitingRepository;
use App\Support\SecretRedactor;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Applies broker stream entries to threads. Each entry runs in one transaction
 * with the thread row locked and the applied (generation, sequence) cursor
 * advanced, so a redelivered entry changes nothing. Events fire after the commit.
 */
class ThreadDriver
{
    /**
     * One log handler per running turn, keyed by run id.
     *
     * @var array<int, StreamEventHandler>
     */
    private array $handlers = [];

    private const TICK_INTERVAL_MS = 1000;

    private const ACTIVITY_WRITE_INTERVAL_MS = 1000;

    private const int SILENT_AFTER_MINUTES = 15;

    /** When this driver began to read. What was said before can still wait in the streams, so it is not silence yet. */
    private readonly CarbonImmutable $listeningSince;

    private int $tickedAtMs = 0;

    /** @var array<int, int> thread id => when a stream line last wrote its activity time */
    private array $activityWrittenAtMs = [];

    /** @var array<int, array{int, int}> thread id => generation and sequence of its current runner's last streamed line, which can arrive twice */
    private array $lastStreamed = [];

    public function __construct(
        private readonly ThreadCommands $commands,
        private readonly YakToolRouter $tools,
        private readonly SecretRedactor $redactor,
        private readonly BrokerStreams $streams,
        private readonly RunawayGuard $guard,
        private readonly TurnFinisher $finisher,
        private readonly RunnerRecovery $recovery,
    ) {
        $this->listeningSince = CarbonImmutable::now();
    }

    public function handle(StreamEntry $entry): void
    {
        $threadId = ThreadChannel::threadId($entry->channel);

        if ($threadId === null) {
            return;
        }

        if (! $entry->fromBroker && ($entry->line['type'] ?? null) === 'stream_event') {
            $this->handleStreamLine($threadId, $entry);

            return;
        }
        /** @var list<object> $events */
        $events = [];

        DB::transaction(function () use ($entry, $threadId, &$events): void {
            $thread = Thread::query()->lockForUpdate()->find($threadId);

            if ($thread === null || ! $this->isOnServerOf($thread, $entry) || ! $this->isNew($thread, $entry)) {
                return;
            }

            $this->apply($thread, $entry, $events);
            $thread->forceFill([
                'applied_generation' => $entry->generation,
                'applied_sequence' => $entry->sequence,
                'last_activity_at' => now(),
            ])->save();
        });

        $this->dispatchAll($events);
    }

    /** A line of another server than the thread's belongs to a runner the thread no longer has. */
    private function isOnServerOf(Thread $thread, StreamEntry $entry): bool
    {
        return ThreadChannel::server($entry->channel) === $thread->sandboxServer();
    }

    /**
     * Streamed token lines arrive tens per second per thread and only feed the delta publisher: no
     * row lock, no agent, question, handler or tracker work. The thread is read without a lock for
     * the generation check, and the line counts as activity with at most one write a second. A
     * stream line does not advance the applied sequence; a later structural line does.
     */
    private function handleStreamLine(int $threadId, StreamEntry $entry): void
    {
        $thread = Thread::query()->find($threadId);

        if ($thread === null || ! $this->isOnServerOf($thread, $entry) || ! $this->isNew($thread, $entry) || $entry->generation !== $thread->runner_generation) {
            return;
        }

        if (isset($this->lastStreamed[$threadId]) && [$entry->generation, $entry->sequence] <= $this->lastStreamed[$threadId]) {
            return;
        }

        $nowMs = now()->getTimestampMs();

        if ($nowMs - ($this->activityWrittenAtMs[$threadId] ?? 0) >= self::ACTIVITY_WRITE_INTERVAL_MS) {
            $this->activityWrittenAtMs[$threadId] = $nowMs;
            Thread::query()->whereKey($threadId)->update(['last_activity_at' => now()]);
        }

        event(new ThreadActivity($thread, $entry->generation, $entry->sequence, $this->redacted($entry->line)));
        $this->lastStreamed[$threadId] = [$entry->generation, $entry->sequence];
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function redacted(array $line): array
    {
        return json_decode($this->redactor::redact(json_encode($line, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)), true) ?? [];
    }

    /**
     * Runs tick() when a second has passed since the last one; the consumer loop asks after every read.
     */
    public function tickIfDue(): void
    {
        $nowMs = now()->getTimestampMs();

        if ($nowMs - $this->tickedAtMs < self::TICK_INTERVAL_MS) {
            return;
        }

        $this->tickedAtMs = $nowMs;
        $this->tick();
    }

    /**
     * Fails the running turn of the thread an entry belongs to.
     */
    public function failTurnOf(StreamEntry $entry): void
    {
        $threadId = ThreadChannel::threadId($entry->channel);

        if ($threadId === null) {
            return;
        }

        $this->withLockedThread($threadId, function (Thread $thread, array &$events) use ($entry): void {
            if (! $this->isOnServerOf($thread, $entry)) {
                return;
            }

            $run = ThreadTurns::runningTurn($thread);

            if ($run !== null) {
                $this->finishTurn($thread, $run, TurnState::Failed, $events);
            }
        });
    }

    /**
     * Periodic work between reads: re-announces turn ends whose event was never
     * dispatched, ends turns whose grace window closed and stops runaway turns.
     * Each step is isolated so one bad turn cannot starve the rest.
     */
    public function tick(): void
    {
        TaskRun::query()
            ->whereNotNull('thread_id')
            ->whereIn('turn_state', [TurnState::Completed, TurnState::Failed, TurnState::StoppedByGuard])
            ->whereNull('completion_event_emitted_at')
            ->get()
            ->each(fn (TaskRun $run) => $this->isolated(fn () => $this->dispatchAll([$this->endEventFor($run)])));

        TaskRun::query()
            ->whereNotNull('thread_id')
            ->where('turn_state', TurnState::Running)
            ->get()
            ->each(fn (TaskRun $run) => $this->isolated(fn () => $this->tickTurn($run)));

        $this->isolated(fn () => $this->recovery->recoverDue());
        $this->isolated(fn () => app(ThreadAgents::class)->failOrphans());
        $this->isolated(function (): void {
            app(ThreadBlockClearer::class)->clearResolved();
        });
        $this->isolated(fn () => app(LostServers::class)->continueReturned());
        $this->isolated(fn () => app(ThreadsAwaitingRepository::class)->rerunAfterUsageLimit());
        $this->isolated(fn () => app(ThreadTurns::class)->resumeWaiting());
    }

    /**
     * Trims the channel's outbound stream to the catch-up window, never past
     * the entry that was just acknowledged.
     */
    public function trimAfterAck(StreamEntry $entry): void
    {
        $cutoff = now()->subMinutes((int) config('yak.threads.stream_catchup_minutes'))->getTimestampMs() . '-0';

        [$cutoffMs, $cutoffSequence] = array_map('intval', explode('-', $cutoff));
        [$entryMs, $entrySequence] = array_map('intval', explode('-', $entry->id) + [1 => 0]);

        $this->streams->trimBefore($entry->channel, [$cutoffMs, $cutoffSequence] > [$entryMs, $entrySequence] ? $entry->id : $cutoff);
    }

    private function tickTurn(TaskRun $run): void
    {
        $this->withLockedThread((int) $run->thread_id, function (Thread $thread, array &$events) use ($run): void {
            $run = ThreadTurns::runningTurn($thread);

            if ($run === null) {
                return;
            }

            $tracker = $this->trackerFor($run);
            $tracker->requestWaiting($run->task !== null && (PendingSteeringMessage::hasQueuedRequestFor($thread, $run->task) || ConflictFixes::isWaitingIn($thread)));
            $this->isolated(function () use ($thread, $run, $tracker, &$events): void {
                $this->applyChange($thread, $run, $tracker, $tracker->tick(CarbonImmutable::now()), $events);
            });

            $this->isolated(fn () => app(ThreadLiveQuestions::class)->expireDue($thread, $run, CarbonImmutable::now()));

            // Behind a silent server the turn neither works nor can be stopped.
            $reason = $run->refresh()->getAttribute('turn_state') === TurnState::Running && app(SandboxServers::class)->isReachable($thread->sandboxServer())
                ? $this->guard->check($run, CarbonImmutable::now(), (int) $run->getAttribute('assistant_turns'))
                : null;

            if ($reason !== null) {
                $this->commands->interrupt($thread);

                if ($run->task !== null) {
                    TaskLogger::warning($run->task, 'turn_stopped_by_guard', ['reason' => $reason]);
                }

                if ($this->finishTurn($thread, $run, TurnState::StoppedByGuard, $events)) {
                    app(ThreadTurns::class)->cancelMessages($run);
                }
                $events[] = fn () => app(GuardStopNotifier::class)->ask($run, $reason, (int) $run->getAttribute('assistant_turns'));

                return;
            }

            $this->isolated(function () use ($thread, $run, &$events): void {
                if ($run->getAttribute('turn_state') === TurnState::Running && $this->isSilent($thread, $run)) {
                    $this->recovery->recoverSilent($thread, $run, $events);
                }
            });
        });
    }

    /**
     * Whether nothing was heard for a long time of a turn that waits for nothing Yak knows of. An open tool call, a
     * background command, an agent or a question can be silent for as long as it needs; the runaway guard ends those.
     */
    private function isSilent(Thread $thread, TaskRun $run): bool
    {
        $cutoff = CarbonImmutable::now()->subMinutes(self::SILENT_AFTER_MINUTES);

        return $this->listeningSince->lessThanOrEqualTo($cutoff)
            && $run->agent_started_at !== null
            && $run->agent_started_at->lessThanOrEqualTo($cutoff)
            && ($thread->last_activity_at === null || $thread->last_activity_at->lessThanOrEqualTo($cutoff))
            // The silence before a start, such as a wait for Claude, is not the silence of the runner it started.
            && ($thread->runner_started_at === null || $thread->runner_started_at->lessThanOrEqualTo($cutoff))
            && $thread->oom_restart === null
            && ($thread->sandboxParent() ?? $thread)->blocked_reason !== ThreadBlockReason::ServerUnreachable
            && ($run->claude_wait['retryAt'] ?? null) === null
            && ! $this->trackerFor($run)->hasOpenWork()
            && ! ThreadAgent::hasRunning($thread->id)
            && ! ($run->task !== null && ThreadLiveQuestions::isOpen($run->task))
            && ! StepHold::gateClosedFor($thread->id)
            && app(SandboxServers::class)->isReachable($thread->sandboxServer());
    }

    /**
     * Runs the work in one transaction with the thread row locked, then fires
     * the collected events.
     *
     * @param  Closure(Thread, list<object>): void  $work
     */
    private function withLockedThread(int $threadId, Closure $work): void
    {
        /** @var list<object> $events */
        $events = [];

        DB::transaction(function () use ($threadId, $work, &$events): void {
            $thread = Thread::query()->lockForUpdate()->find($threadId);

            if ($thread === null) {
                return;
            }

            $work($thread, $events);
            $thread->save();
        });

        $this->dispatchAll($events);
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

    private function isNew(Thread $thread, StreamEntry $entry): bool
    {
        return [$entry->generation, $entry->sequence] > [(int) $thread->getAttribute('applied_generation'), (int) $thread->getAttribute('applied_sequence')];
    }

    /**
     * @param  list<object>  $events
     */
    private function apply(Thread $thread, StreamEntry $entry, array &$events): void
    {
        $line = $entry->line;

        // Only the broker's own stream field marks a broker line; a runner line that claims to be one is dropped.
        if ($entry->fromBroker) {
            $this->applyBrokerLine($thread, $entry, $events);

            return;
        }

        if (str_starts_with((string) ($line['type'] ?? ''), 'broker')) {
            return;
        }

        $isStarted = BrokerLine::runnerEvent($line) === 'started';

        if ($isStarted ? $entry->generation < $thread->runner_generation : $entry->generation !== $thread->runner_generation) {
            return;
        }

        // Until the new runner says it started, the known generation is that of the runner it replaces.
        if (! $isStarted && $thread->runner_state === RunnerState::Starting) {
            return;
        }

        $content = $line['content'] ?? null;
        $line = $this->redacted($line);

        // What a person would read and accept is then not the file on disk.
        if (is_string($content) && ($line['content'] ?? null) !== $content) {
            $line['isRedacted'] = true;
        }

        $run = ThreadTurns::activeTurn($thread);

        if ($isStarted && $this->isReplacedStart($thread, $run)) {
            // Ended now and known by its generation, so its exit is not taken for that of the runner the restart starts.
            $this->commands->kill($thread);
            $thread->forceFill(['runner_generation' => $entry->generation]);

            return;
        }

        if ($isStarted) {
            // A reopened thread numbers its lines from the start again.
            unset($this->lastStreamed[$thread->id]);
            $thread->forceFill([
                'runner_state' => $run === null ? RunnerState::Idle : RunnerState::Busy,
                'runner_generation' => $entry->generation,
                'runner_holds_generation' => ($line['holdsSteps'] ?? false) === true ? $entry->generation : null,
                'runner_started_at' => now(),
            ]);
        }

        if (($line['type'] ?? null) === 'yak.tool_call') {
            $this->answerToolCall($thread, $entry, $line);

            return;
        }

        app(ThreadAgents::class)->apply($thread, $run, $line, $events);

        if (($line['type'] ?? null) === 'runner' && ($line['event'] ?? null) === 'commands') {
            app(SlashCommands::class)->capture($thread, $line);
        }

        if (($line['type'] ?? null) === 'runner' && ($line['event'] ?? null) === 'context_usage') {
            $this->recordAutoCompact($thread, $line);
        }

        if (($line['type'] ?? null) === 'system' && ($line['subtype'] ?? null) === 'compact_boundary' && ($line['parent_tool_use_id'] ?? null) === null && ($line['agent_id'] ?? null) === null) {
            $this->recordCompaction($thread, $line);
        }

        $run ??= $this->openAgentFollowUp($thread, $line, $events);

        if ($run?->claude_wait !== null && ($line['type'] ?? null) === 'assistant' && ($line['is_api_error_message'] ?? false) !== true && ! isset($line['agent_id']) && ! isset($line['parent_tool_use_id'])) {
            $this->recovery->claudeIsBack($thread, $run, $events);
        }

        $this->applyQuestionLine($thread, $run, $line);

        // A settings file that differed from its baseline keeps the thread stopped, even once the file is back.
        if (BrokerLine::runnerEvent($line) === 'auto_mode_unavailable' && ($line['settingsChanged'] ?? false) === true) {
            foreach ([$thread, SettingsBaseline::owner($thread)] as $record) {
                if ($record->settings_changed_at === null) {
                    $record->forceFill(['settings_changed_at' => now()])->save();
                }
            }

            if (SettingsBaseline::recordStop($thread, $line)) {
                $ownerId = SettingsBaseline::owner($thread)->id;
                $events[] = fn () => InspectSettingsStopJob::dispatch($ownerId);
                HoldAnswerers::refreshSoon(SettingsBaseline::owner($thread));
            }
        }

        // A runner that cannot run in auto mode (repository settings turn it off, or the session left it) stops its session: the turn ends there.
        $isBlocked = BrokerLine::runnerEvent($line) === 'auto_mode_unavailable' && ($line['blocked'] ?? false) === true;

        if ($run !== null && $isBlocked && $run->getAttribute('finished_at') === null) {
            if ($run->task !== null) {
                ($this->handlers[$run->id] ??= new StreamEventHandler($run->task))->handle($line);
            }

            if ($this->finishTurn($thread, $run, TurnState::Failed, $events)) {
                app(ThreadTurns::class)->cancelMessages($run);
            }

            $this->endBlockedRunner($thread);
            $events[] = new ThreadActivity($thread, $entry->generation, $entry->sequence, $line);

            return;
        }

        if ($isBlocked) {
            $this->endBlockedRunner($thread);
        }

        if ($run !== null && $run->task !== null) {
            ($this->handlers[$run->id] ??= new StreamEventHandler($run->task))->handle($line);
        }

        if ($run !== null && ($line['type'] ?? null) === 'runner' && ($line['event'] ?? null) === 'memory_pressure') {
            app(SandboxMemory::class)->recordWarning($run, $line);
        }

        if ($run !== null && ($runnerError = StreamEventHandler::runnerError($line)) !== null && $runnerError !== '') {
            app(RunnerFailures::class)->record($run, $runnerError);
        }

        if ($run !== null && ($line['type'] ?? null) === 'runner' && ($line['event'] ?? null) === 'shared_files_changed' && ! $thread->sharesParentSandbox()) {
            foreach (array_filter((array) ($line['names'] ?? []), is_string(...)) as $name) {
                $events[] = fn () => CollectSharedFileJob::dispatch($thread->id, $run->id, $name);
            }
        }

        if ($run !== null) {
            $this->applyToTurn($thread, $run, $line, CarbonImmutable::now(), $events);
        }

        $events[] = new ThreadActivity($thread, $entry->generation, $entry->sequence, $line);
    }

    /**
     * A runner that comes up after its turn was already given to a restart that waits for its time. Taking it as the
     * thread's runner would cancel that restart, and the tracker of such a turn ignores everything the runner says.
     */
    private function isReplacedStart(Thread $thread, ?TaskRun $run): bool
    {
        return $thread->runner_state === RunnerState::None
            && $run?->turn_state === TurnState::Running
            && ($this->trackerFor($run)->state()['ended'] ?? false) === true;
    }

    /** A blocked runner refuses every later turn, so the next turn starts a new one, which checks the settings anew. */
    private function endBlockedRunner(Thread $thread): void
    {
        $this->commands->kill($thread);
        $thread->forceFill(['runner_state' => RunnerState::None]);
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function applyQuestionLine(Thread $thread, ?TaskRun $run, array $line): void
    {
        $event = BrokerLine::runnerEvent($line);

        if ($event === 'question') {
            app(ThreadLiveQuestions::class)->open($thread, $run, $line);
        } elseif ($event === 'question_closed' && $run?->task !== null) {
            app(ThreadLiveQuestions::class)->runnerClosed($run->task, $line);
        } elseif ($event === 'held') {
            app(StepHolds::class)->open($thread, $run, $line);
        } elseif ($event === 'auto_mode_unavailable') {
            // Shown in the thread: its steps stay held and nothing classifies them, or the turn did not run at all.
            $payload = ['cause' => StreamEventHandler::autoModeOffCause($line), 'setting' => StreamEventHandler::autoModeOffSetting($line), 'blocked' => ($line['blocked'] ?? false) === true, 'settingsChanged' => ($line['settingsChanged'] ?? false) === true];
            DB::afterCommit(fn () => rescue(fn () => app(ThreadEventPublisher::class)->append($thread->id, 'auto_mode.off', $payload)));
        }
    }

    /**
     * @param  list<object>  $events
     */
    private function applyBrokerLine(Thread $thread, StreamEntry $entry, array &$events): void
    {
        $line = $entry->line;
        $event = BrokerLine::event($line);

        if ($event === 'no_runner' || $event === 'broker_started' || $event === 'restarted') {
            $this->recoverLostRunner($thread, $entry, $line, $events);
        }

        // A runner that is gone takes its agents with it and will never report them finished.
        if (in_array($event, ['broker_started', 'restarted'], true) || ($event === 'no_runner' && $entry->generation >= $thread->runner_generation)) {
            app(ThreadAgents::class)->failRunning($thread, $events);
            app(ThreadLiveQuestions::class)->abandonForThread($thread);
        }

        if ($event === 'line_dropped') {
            $task = ThreadTurns::activeTurn($thread)?->task;

            if ($task !== null) {
                TaskLogger::warning($task, 'runner_line_dropped', ['bytes' => (int) ($line['bytes'] ?? 0)]);
            }
        }

        if ($event === 'runner_exited' || $event === 'start_refused') {
            $generation = (int) ($line['generation'] ?? $entry->generation);

            if (! $this->isCurrentRunner($thread, $generation)) {
                return;
            }

            $endedForGood = ThreadTurns::activeTurn($thread) === null
                && ($thread->runner_state === RunnerState::Stopping || $thread->status === ThreadStatus::Closed);

            $isConfirmed = $this->hasConfirmedRunner($thread);
            $thread->forceFill(['runner_state' => RunnerState::None, 'runner_generation' => $generation]);
            $isConfirmed && $this->commands->revokePlaceholder($thread);
            app(ThreadAgents::class)->failRunning($thread, $events);
            app(ThreadLiveQuestions::class)->abandonForThread($thread);

            // The runner refused its start line: it is an older one than this release delivers, so the restart delivers again.
            if (($line['exit_code'] ?? null) === RunnerDelivery::OUTDATED_EXIT_CODE) {
                RunnerDelivery::forget($thread);
                $run = ThreadTurns::runningTurn($thread);
                $run !== null && app(RunnerFailures::class)->record($run, RunnerFailures::OUTDATED_RUNNER);
            }

            if (! $endedForGood) {
                $this->recovery->recover($thread, $events);
            }

            if (! $isConfirmed && ThreadTurns::runningTurn($thread) === null) {
                $this->commands->revokePlaceholder($thread);
            }

            if ($endedForGood) {
                $events[] = function () use ($entry): void {
                    $this->streams->delete($entry->channel);
                    $this->streams->unregister($entry->channel);
                };
            }
            $events[] = new RunnerExited($thread, $generation, isset($line['exit_code']) ? (int) $line['exit_code'] : null);
        }

        $events[] = new ThreadActivity($thread, $entry->generation, $entry->sequence, $line);
    }

    /**
     * Whether the thread's placeholder belongs to a runner that said it started. Until then the runner that was lost can
     * be an older one, and revoking would lock out the one that is still coming up. A restart replaces the placeholder.
     */
    private function hasConfirmedRunner(Thread $thread): bool
    {
        return ! in_array($thread->runner_state, [RunnerState::Starting, RunnerState::None], true);
    }

    /**
     * Whether a broker line about a runner's end belongs to the runner the thread counts on. A starting
     * thread's runner_generation is still the last confirmed runner, which was already given up on, and
     * the runner being started carries a newer generation even when it dies before it says started.
     */
    private function isCurrentRunner(Thread $thread, int $generation): bool
    {
        return $thread->runner_state === RunnerState::Starting
            ? $generation > $thread->runner_generation
            : $generation === $thread->runner_generation;
    }

    /**
     * A broker restart, or a message for a runner that is not there, means the
     * runner of a running turn is gone. A no_runner line only counts for a uuid
     * the turn still waits on and for the current generation.
     *
     * @param  array<string, mixed>  $line
     * @param  list<object>  $events
     */
    private function recoverLostRunner(Thread $thread, StreamEntry $entry, array $line, array &$events): void
    {
        $run = ThreadTurns::runningTurn($thread);

        // A restarted broker killed every runner, so an idle thread must start a new one for its next turn.
        if ($run === null && BrokerLine::event($line) !== 'no_runner' && in_array($thread->runner_state, [RunnerState::Idle, RunnerState::Busy], true)) {
            $thread->forceFill(['runner_state' => RunnerState::None]);
            $this->commands->revokePlaceholder($thread);

            return;
        }

        // A restart also kills a runner that was still starting, and its start is never confirmed.
        $lostStates = BrokerLine::event($line) === 'no_runner'
            ? [RunnerState::Idle, RunnerState::Busy]
            : [RunnerState::Idle, RunnerState::Busy, RunnerState::Starting];

        if ($run === null || ! in_array($thread->runner_state, $lostStates, true)) {
            return;
        }

        // The driver can read the restart after it sent a new start, which the restarted broker then runs.
        if ($thread->runner_state === RunnerState::Starting && $thread->runner_started_at !== null && (int) $entry->id < $thread->runner_started_at->getTimestampMs()) {
            return;
        }

        if (BrokerLine::event($line) === 'no_runner') {
            $isOutstanding = $entry->generation >= $thread->runner_generation
                && ThreadTurnMessage::query()
                    ->where('task_run_id', $run->id)
                    ->where('uuid', (string) ($line['uuid'] ?? ''))
                    ->whereIn('state', [TurnMessageState::Sent, TurnMessageState::Queued])
                    ->exists();

            if (! $isOutstanding) {
                return;
            }
        }

        $isConfirmed = $this->hasConfirmedRunner($thread);
        $isConfirmed && $this->commands->revokePlaceholder($thread);
        $this->recovery->recover($thread, $events);

        if (! $isConfirmed && ThreadTurns::runningTurn($thread) === null) {
            $this->commands->revokePlaceholder($thread);
        }
    }

    /**
     * Runs a Yak tool once per call id and sends the result to the runner. A
     * redelivered call that was already answered, or whose answer is still
     * pending, runs nothing.
     *
     * @param  array<string, mixed>  $line
     */
    private function answerToolCall(Thread $thread, StreamEntry $entry, array $line): void
    {
        $call = YakToolCall::fromLine($line);

        if ($call === null) {
            return;
        }

        DB::table('thread_tool_calls')->insertOrIgnore([
            'thread_id' => $thread->id,
            'call_id' => $call->callId,
            'generation' => $entry->generation,
            'tool' => $call->tool,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $record = DB::table('thread_tool_calls')->where('thread_id', $thread->id)->where('call_id', $call->callId);

        if ((clone $record)->value('answered_at') !== null || (clone $record)->value('pending_at') !== null) {
            return;
        }

        try {
            $result = $this->tools->handle($thread, $call);
        } catch (Throwable $exception) {
            report($exception);
            $result = new YakToolResult(true, $this->redactor::redact($exception->getMessage()));
        }

        if ($result->isPending) {
            $record->update(['pending_at' => now()]);

            return;
        }

        app(YakToolAnswers::class)->answer($thread, $call->callId, $result);
    }

    /**
     * @param  list<object>  $events
     */
    private function dispatchAll(array $events): void
    {
        $this->finisher->dispatch($events);
    }

    private function endEventFor(TaskRun $run): object
    {
        return $run->getAttribute('turn_state') === TurnState::Completed ? new TurnCompleted($run) : new TurnFailed($run);
    }

    /**
     * Claude takes a turn by itself when an agent or workflow finishes: the first line of its reply, with no
     * turn active and an agent waiting to be answered, opens a run of kind AgentFollowUp. Nobody wrote a prompt
     * for it, so it has no message; it ends like any other turn, when its result and the grace window have passed.
     *
     * @param  array<string, mixed>  $line
     * @param  list<object>  $events
     */
    private function openAgentFollowUp(Thread $thread, array $line, array &$events): ?TaskRun
    {
        $type = $line['type'] ?? null;
        $isMain = ($line['parent_tool_use_id'] ?? null) === null && ($line['agent_id'] ?? null) === null;
        $startsReply = $isMain && ($type === 'assistant' || ($type === 'system' && ($line['subtype'] ?? null) === 'init'));

        if (! $startsReply) {
            return null;
        }

        if (! ThreadAgent::isEnabled()) {
            return null;
        }

        $agents = app(ThreadAgents::class)->unclaimed($thread);
        $origin = $agents->isEmpty() ? null : (TaskRun::query()->find($agents->first()->task_run_id) ?? TaskRun::query()->where('thread_id', $thread->id)->latest('id')->first());

        if ($origin === null) {
            return null;
        }

        // Claude is already replying, so this turn cannot wait for the checks that start one. A thread that is
        // blocked or no longer Yak's records the reply as failed and says nothing: the person has already been told why.
        $isRefused = ! in_array($thread->blocked_reason, [null, ThreadBlockReason::ServerUnreachable], true) || ! app(ThreadOwnership::class)->yakMayFinishReply($thread) || ! $thread->isOpen();
        $now = now();

        $run = TaskRun::query()->create([
            'yak_task_id' => $origin->yak_task_id,
            'kind' => TaskRunKind::AgentFollowUp,
            'repo' => $origin->repo,
            'source' => $origin->source,
            'mode' => $origin->mode,
            'thread_id' => $thread->id,
            'claude_account_id' => $thread->runner_claude_account_id ?? $thread->claude_account_id,
            'driver_user_id' => $origin->driver_user_id,
            'model' => $thread->model,
            'effort' => $thread->effort,
            'turn_state' => $isRefused ? TurnState::Failed : TurnState::Running,
            'started_at' => $now,
            'agent_started_at' => $now,
        ] + ($isRefused ? ['finished_at' => $now, 'completion_event_emitted_at' => $now, 'completion_dispatched_at' => $now] : []));

        ThreadAgent::query()->whereKey($agents->modelKeys())->update(['follow_up_run_id' => $run->id]);

        if ($isRefused) {
            return null;
        }

        // The slot is taken through the account's own lock. A full account does not turn a reply that is already running into a waiting one.
        if ($run->claudeAccount !== null && ! app(AccountConcurrency::class)->acquire($run->claudeAccount, $run)) {
            $run->forceFill(['turn_state' => TurnState::Running, 'account_slot_held_at' => $now])->save();
        }

        $thread->forceFill(['runner_state' => RunnerState::Busy] + ($thread->lock_holder === ThreadLockHolder::None ? [
            'lock_holder' => ThreadLockHolder::Sandbox,
            'lock_turn_id' => (string) $run->id,
            'lock_acquired_at' => $now,
        ] : []));
        $events[] = new TurnStarted($run);

        return $run;
    }

    /**
     * Feeds one runner line to the turn's tracker and applies what it reports.
     *
     * @param  array<string, mixed>  $line
     * @param  list<object>  $events
     */
    private function applyToTurn(Thread $thread, TaskRun $run, array $line, CarbonImmutable $at, array &$events): void
    {
        $tracker = $this->trackerFor($run);
        $type = $line['type'] ?? null;

        // A sub-agent's messages belong to its own run of steps and do not count towards the turn's.
        if ($type === 'assistant' && ($line['parent_tool_use_id'] ?? null) === null && ($line['agent_id'] ?? null) === null) {
            $run->setAttribute('assistant_turns', (int) $run->getAttribute('assistant_turns') + 1);
        }

        if ($type === 'assistant') {
            $this->recordContextUsage($thread, $run, $line);
        }

        if ($type === 'result') {
            $run->setAttribute('last_result_event', $line);

            // The session never started, for example because its file is missing. The runner exits next, without a reason.
            if (isset($line['startup_failure_reason'])) {
                app(RunnerFailures::class)->record($run, (string) ($line['errors'][0] ?? $line['startup_failure_reason']));
            }
        }

        if ($type === 'system' && ($line['subtype'] ?? null) === 'init' && isset($line['session_id'])) {
            $run->setAttribute('session_id', (string) $line['session_id']);
            ThreadSession::query()->firstOrCreate(
                ['thread_id' => $thread->id, 'session_id' => (string) $line['session_id']],
                ['kind' => ThreadSessionKind::Main],
            );
        }

        if ($type === 'rate_limit_event' && $run->claude_account_id !== null) {
            app(UsageReadings::class)->record($run->claude_account_id, $line, $at, $thread->model);
        }

        $this->applyChange($thread, $run, $tracker, $tracker->apply($line, $at), $events);
    }

    /**
     * The context a session holds is the input side of its latest assistant message. A sub-agent's
     * messages run in a context of their own and are skipped. A result line sums a whole turn, so it
     * is not used.
     *
     * @param  array<string, mixed>  $line
     */
    private function recordContextUsage(Thread $thread, TaskRun $run, array $line): void
    {
        $usage = $line['message']['usage'] ?? null;
        $sessionId = (string) ($line['session_id'] ?? $run->getAttribute('session_id'));

        if (! is_array($usage) || ($line['parent_tool_use_id'] ?? null) !== null || ($line['agent_id'] ?? null) !== null || $sessionId === '') {
            return;
        }

        $context = [
            'input' => (int) ($usage['input_tokens'] ?? 0),
            'cacheRead' => (int) ($usage['cache_read_input_tokens'] ?? 0),
            'cacheCreation' => (int) ($usage['cache_creation_input_tokens'] ?? 0),
        ];

        if (array_sum($context) > 0) {
            ThreadSession::query()->where('thread_id', $thread->id)->where('session_id', $sessionId)->update(['context_usage' => json_encode($context)]);
        }
    }

    /**
     * A compaction leaves the session holding its summary, so the meter shows that at once instead of waiting
     * for the next assistant message. The page loads its props again to pick it up.
     *
     * @param  array<string, mixed>  $line
     */
    private function recordCompaction(Thread $thread, array $line): void
    {
        $postTokens = $line['compact_metadata']['post_tokens'] ?? null;
        $session = is_string($line['session_id'] ?? null)
            ? ThreadSession::query()->where('thread_id', $thread->id)->where('session_id', $line['session_id'])->first()
            : $thread->activeSession();

        if (! is_int($postTokens) || $session === null) {
            return;
        }

        $session->update(['context_usage' => ['input' => $postTokens, 'cacheRead' => 0, 'cacheCreation' => 0]]);
        ThreadPageRevision::bump($thread->id);
    }

    /**
     * When Claude Code compacts the session on its own, as the runner reads it after each turn. The page loads
     * its props again only when that changed, which is rare: the first read and a change of model.
     *
     * @param  array<string, mixed>  $line
     */
    private function recordAutoCompact(Thread $thread, array $line): void
    {
        $session = $thread->activeSession();
        $autoCompact = [
            'threshold' => is_int($line['autoCompactThreshold'] ?? null) ? $line['autoCompactThreshold'] : null,
            'enabled' => ($line['isAutoCompactEnabled'] ?? false) === true,
            'model' => is_string($line['model'] ?? null) ? $line['model'] : null,
        ];

        if ($session === null || $session->auto_compact === $autoCompact) {
            return;
        }

        $session->update(['auto_compact' => $autoCompact]);
        ThreadPageRevision::bump($thread->id);
    }

    private function trackerFor(TaskRun $run): TurnTracker
    {
        return ThreadTurns::trackerFor($run);
    }

    /**
     * @param  list<object>  $events
     */
    private function applyChange(Thread $thread, TaskRun $run, TurnTracker $tracker, TurnTrackerChange $change, array &$events): void
    {
        $run->setAttribute('tracker_state', json_encode($tracker->state(), JSON_THROW_ON_ERROR));
        $run->setAttribute('recorded_cost_usd', round((float) $run->getAttribute('recorded_cost_usd') + $change->costDeltaUsd, 4));

        if ($change->modelUsage !== []) {
            $run->model_usage = TurnCost::addModelUsage($run->model_usage, $change->modelUsage);
        }

        foreach ($change->uuidStates as $uuid => $state) {
            $isMoved = $this->moveMessage($run, (string) $uuid, $state);

            // The start of a turn records its prompt. A message read later has no other record of its place among the replies.
            if ($isMoved && $state === TurnMessageState::Started && (string) $uuid !== (string) $run->getAttribute('prompt_uuid')) {
                $events[] = fn () => app(ThreadEventPublisher::class)->append($thread->id, 'message.state', ['uuid' => (string) $uuid, 'state' => $state->value]);
            }

            if ((string) $uuid !== (string) $run->getAttribute('prompt_uuid') || $run->agent_started_at !== null) {
                continue;
            }

            // A restarted runner that completes the prompt without starting it found it in the session: the lost
            // runner had read it. Claude skips it and gives no reply, so it is told to carry on.
            $isAlreadyRead = $state === TurnMessageState::Completed && (int) $run->getAttribute('restart_count') > 0;

            if ($isAlreadyRead && $this->recovery->endIfRepositoryBecamePublic($thread, $run, $events)) {
                continue;
            }

            if ($isAlreadyRead) {
                $tracker->track($this->recovery->sendContinuation($thread, $run));
                $run->setAttribute('tracker_state', json_encode($tracker->state(), JSON_THROW_ON_ERROR));
            }

            if ($state === TurnMessageState::Started || $isAlreadyRead) {
                $run->forceFill(['agent_started_at' => now(), 'turn_state' => TurnState::Running]);
                $thread->forceFill(['runner_state' => RunnerState::Busy]);
                $events[] = new TurnStarted($run);
            }
        }

        $run->save();

        if ($change->failure?->kind === AccountFailureKind::ProxyRejected) {
            $this->recovery->recoverFromRefusedCredentials($thread, $events);

            return;
        }

        if ($change->apiError !== null) {
            $this->recovery->waitForClaude($thread, $run, $change->apiError, $events);

            return;
        }

        $reason = $change->failure === null ? null : $this->blockReasonFor($change->failure);

        if ($reason !== null) {
            $account = $run->claudeAccount ?? $thread->claudeAccount;
            // A person already switched the thread, so the problem of the earlier account does not hold it up.
            $isSwitched = $account !== null && $thread->claude_account_id !== null && $account->id !== $thread->claude_account_id;

            if (! $isSwitched) {
                $thread->forceFill(['blocked_reason' => $reason, 'blocked_at' => now()]);
            }

            if ($change->failure->kind === AccountFailureKind::AuthFailed) {
                $account?->markInvalid('The Claude API rejected the credential.');
            }

            if ($change->failure->kind === AccountFailureKind::UsageLimit) {
                $account?->recordUsageLimit($change->failure->resetsAt, $thread->model);
            }

            $this->commands->interrupt($thread);
            $this->finishTurn($thread, $run, TurnState::Failed, $events);

            if ($isSwitched) {
                $events = array_map(fn (object $event): object => $event instanceof TurnFailed ? new TurnFailed($event->run, isContinued: true) : $event, $events);
                $events[] = fn () => ContinueSwitchedThreadJob::dispatch($run->id);
            }

            // For a thread that is not switched, its block sends the notice.
            if ($isSwitched && $account !== null && $change->failure->kind === AccountFailureKind::UsageLimit) {
                $events[] = fn () => app(UsageLimitNotice::class)->send($account, $account->usage_limit_resets_at, $run->driver);
            }

            return;
        }

        if ($change->ended && ! $change->waitingOnBackgroundTask) {
            $this->finishTurn($thread, $run, TurnState::Completed, $events);
        }
    }

    /** False when the turn has no message with this uuid. */
    private function moveMessage(TaskRun $run, string $uuid, TurnMessageState $state): bool
    {
        $message = ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('uuid', $uuid)->first();

        if ($message === null) {
            return false;
        }

        $message->forceFill(['state' => $state])->save();

        // An answer to held steps reached Claude only now; until then the steps keep the gate closed. A message can reach
        // Completed without a Started line.
        if (in_array($state, [TurnMessageState::Started, TurnMessageState::Completed], true)) {
            StepHold::markSentBy($uuid);
        }

        if ($uuid === (string) $run->getAttribute('prompt_uuid')) {
            ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('kind', TurnMessageKind::Steer)->whereNull('pending_steering_message_id')->where('created_at', '<=', $message->created_at)->whereIn('state', [TurnMessageState::Sent, TurnMessageState::Queued])->update(['state' => $state]);
        }

        $column = match ($state) {
            TurnMessageState::Queued => 'delivered_at',
            TurnMessageState::Started => 'absorbed_at',
            default => null,
        };

        if ($column !== null && $message->pending_steering_message_id !== null) {
            PendingSteeringMessage::query()->whereKey($message->pending_steering_message_id)->whereNull($column)->update([$column => now()]);
        }

        return true;
    }

    /**
     * The one place an account failure becomes a thread block reason; null
     * means the failure is transient and the turn carries on.
     */
    private function blockReasonFor(AccountFailure $failure): ?ThreadBlockReason
    {
        return $failure->kind->blockReason();
    }

    /**
     * @param  list<object>  $events
     */
    private function finishTurn(Thread $thread, TaskRun $run, TurnState $to, array &$events): bool
    {
        unset($this->handlers[$run->id]);

        return $this->finisher->finish($thread, $run, $to, $events);
    }
}
