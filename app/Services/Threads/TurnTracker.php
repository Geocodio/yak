<?php

namespace App\Services\Threads;

use App\DataTransferObjects\TurnTrackerChange;
use App\Enums\TurnMessageState;
use App\Services\ClaudeAccounts\AccountFailure;
use App\Services\ClaudeAccounts\AccountFailureClassifier;
use App\Services\ClaudeAccounts\AccountFailureKind;
use App\Services\ClaudeAccounts\ClaudeApiError;
use Carbon\CarbonImmutable;

/**
 * Decides when a runner turn has ended. Pure logic: time only enters through
 * the injected `$at` and `$now`.
 */
class TurnTracker
{
    private const array AGENT_TASK_TYPES = ['local_agent', 'local_workflow'];

    /** @var array<string, TurnMessageState> */
    private array $uuids = [];

    /**
     * Uuids of messages the runner pushed into the session on its own. They never hold the turn open.
     *
     * @var array<string, true>
     */
    private array $ignoredUuids = [];

    private int $backgroundTaskCount = 0;

    private int $agentTaskCount = 0;

    private bool $isRequestWaiting = false;

    /** @var array<string, true> */
    private array $openToolUses = [];

    private int $resultCount = 0;

    /**
     * Claude wrote after its last result, so a reply is under way. A message the runner pushes with
     * priority `now` interrupts the work and draws a result mid-reply; the reply goes on after it.
     */
    private bool $isReplying = false;

    /**
     * The runner sent a memory warning with priority `now`. The result of the reply it interrupts is not the end:
     * Claude answers the warning next.
     */
    private bool $isAwaitingInterruptResult = false;

    private ?CarbonImmutable $lastActivityAt = null;

    private bool $ended = false;

    private ?AccountFailure $failure = null;

    private ?CarbonImmutable $rateLimitResetsAt = null;

    private ?string $rateLimitType = null;

    /** @var array<string, float> */
    private array $sessionTotals = [];

    private float $costUsd = 0.0;

    private bool $interrupted = false;

    private bool $runnerExited = false;

    /**
     * With `$ignoresAgentTasks` the agents and workflows Claude runs in the background do not hold the turn
     * open: they are tracked on their own, and a reply ends when its own work is over. While a request waits, the
     * agents hold the turn after all, and the turn ends `$waitingRequestGraceSeconds` after its last activity
     * instead of after the grace window.
     */
    public function __construct(private readonly int $graceSeconds, private readonly bool $ignoresAgentTasks = false, private readonly int $waitingRequestGraceSeconds = 2) {}

    /**
     * Whether a request waits behind this turn. Set before each tick; it is not stored with the state.
     */
    public function requestWaiting(bool $isWaiting): void
    {
        $this->isRequestWaiting = $isWaiting;
    }

    public function track(string $uuid): void
    {
        if (! isset($this->ignoredUuids[$uuid])) {
            $this->uuids[$uuid] ??= TurnMessageState::Sent;
        }
    }

    private function ignore(string $uuid): void
    {
        if ($uuid !== '') {
            $this->ignoredUuids[$uuid] = true;
            unset($this->uuids[$uuid]);
        }
    }

    /**
     * A new runner generation replaces the one that was lost: uuids that had
     * started there will never complete, so they are cancelled and the turn
     * carries on. Sent and queued uuids stay because recovery re-sends them,
     * except the `$replaced` ones, which a new message stands in for.
     *
     * @param  list<string>  $replaced
     */
    public function abandonStarted(CarbonImmutable $at, array $replaced = []): void
    {
        foreach ($this->uuids as $uuid => $state) {
            if ($state === TurnMessageState::Started || in_array((string) $uuid, $replaced, true)) {
                $this->uuids[$uuid] = TurnMessageState::Cancelled;
            }
        }

        $this->openToolUses = [];
        // Background commands and agents died with the runner, and the new one never reports them finished.
        $this->backgroundTaskCount = 0;
        $this->agentTaskCount = 0;
        $this->isReplying = false;
        $this->isAwaitingInterruptResult = false;
        $this->ended = false;
        $this->runnerExited = false;
        $this->lastActivityAt = $at;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    public function apply(array $line, CarbonImmutable $at): TurnTrackerChange
    {
        if ($this->ended) {
            return new TurnTrackerChange(resultCount: $this->resultCount);
        }

        // An agent's own steps are not the turn's: its open tool calls would hold the turn open and its
        // results would restart the grace window. A foreground agent stays covered by the Agent call that started it.
        if ($this->ignoresAgentTasks && in_array($line['type'] ?? null, ['assistant', 'user'], true) && (isset($line['agent_id']) || isset($line['parent_tool_use_id']))) {
            return new TurnTrackerChange(resultCount: $this->resultCount);
        }

        $moved = [];
        $costDelta = 0.0;
        $modelUsage = [];
        $failure = null;
        $apiError = null;
        $ends = false;
        $type = $line['type'] ?? null;

        switch (true) {
            case $type === 'command_lifecycle':
                $moved = $this->advance((string) ($line['command_uuid'] ?? ''), TurnMessageState::tryFrom((string) ($line['state'] ?? '')));
                break;
            case $type === 'system' && ($line['subtype'] ?? null) === 'background_tasks_changed':
                $tasks = (array) ($line['tasks'] ?? []);
                $this->agentTaskCount = count(array_filter($tasks, fn (mixed $task): bool => in_array($task['task_type'] ?? null, self::AGENT_TASK_TYPES, true)));
                $this->backgroundTaskCount = count(array_filter($tasks, fn (mixed $task): bool => ! $this->ignoresAgentTasks || ! in_array($task['task_type'] ?? null, self::AGENT_TASK_TYPES, true)));
                $this->lastActivityAt = $at;
                break;
            case $type === 'assistant':
                if (! isset($line['agent_id']) && ! isset($line['parent_tool_use_id'])) {
                    $this->isReplying = true;
                    $this->isAwaitingInterruptResult = false;
                    $this->lastActivityAt = $at;
                }
                foreach ($this->contentBlocks($line, 'tool_use') as $block) {
                    if (isset($block['id'])) {
                        $this->openToolUses[(string) $block['id']] = true;
                    }
                }
                break;
            case $type === 'user':
                foreach ($this->contentBlocks($line, 'tool_result') as $block) {
                    unset($this->openToolUses[(string) ($block['tool_use_id'] ?? '')]);
                }
                $this->lastActivityAt = $at;
                break;
            case $type === 'rate_limit_event':
                $limit = AccountFailureClassifier::rateLimitFrom($line);
                if ($limit !== null) {
                    $this->rateLimitResetsAt = $limit['resetsAt'];
                    $this->rateLimitType = $limit['type'];
                }
                break;
            case $type === 'result':
                $this->resultCount++;
                $this->isReplying = $this->isAwaitingInterruptResult;
                $this->isAwaitingInterruptResult = false;
                $this->openToolUses = [];
                $this->lastActivityAt = $at;
                $sessionId = (string) ($line['session_id'] ?? '');
                $recorded = $this->sessionTotals[$sessionId] ?? 0.0;
                $costDelta = TurnCost::deltaUsd($line, $recorded);
                $modelUsage = TurnCost::modelUsage($line);
                $this->sessionTotals[$sessionId] = TurnCost::sessionTotalUsd($line, $recorded);
                $this->costUsd += $costDelta;
                $classified = (new AccountFailureClassifier)->classify($line);
                if ($classified !== null && $classified->endsTurn()) {
                    $failure = $classified->withRateLimit($this->rateLimitResetsAt, $this->rateLimitType);
                    $this->failure = $failure;
                    $ends = true;
                }
                $apiError = ClaudeApiError::fromLine($line);
                $ends = $ends || $apiError !== null;
                break;
            case $type === 'runner' && ($line['event'] ?? null) === 'memory_pressure':
                $this->ignore((string) ($line['uuid'] ?? ''));
                $this->isReplying = true;
                $this->isAwaitingInterruptResult = true;
                $this->lastActivityAt = $at;
                break;
            case $type === 'runner' && ($line['event'] ?? null) === 'interrupted':
                // A stop cancels the queued warning too, so no reply follows.
                $this->isReplying = false;
                $this->isAwaitingInterruptResult = false;
                $this->interrupted = true;
                break;
            case $type === 'broker.runner_exited':
                $this->runnerExited = true;
                $ends = true;
                break;
        }

        if ($ends) {
            $this->ended = true;
        }

        return new TurnTrackerChange(
            ended: $ends,
            uuidStates: $moved,
            resultCount: $this->resultCount,
            failure: $failure,
            costDeltaUsd: $costDelta,
            modelUsage: $modelUsage,
            apiError: $apiError,
            waitingOnBackgroundTask: ! $ends && $this->isWaitingOnBackgroundTask($at),
        );
    }

    public function tick(CarbonImmutable $now): TurnTrackerChange
    {
        if ($this->ended) {
            return new TurnTrackerChange(resultCount: $this->resultCount);
        }

        $ends = ! $this->isHeldOpenByTasks() && $this->othersSettled($now);

        if ($ends) {
            $this->ended = true;
        }

        return new TurnTrackerChange(
            ended: $ends,
            resultCount: $this->resultCount,
            waitingOnBackgroundTask: $this->isWaitingOnBackgroundTask($now),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function state(): array
    {
        return [
            'grace_seconds' => $this->graceSeconds,
            'ignores_agent_tasks' => $this->ignoresAgentTasks,
            'waiting_request_grace_seconds' => $this->waitingRequestGraceSeconds,
            'agent_task_count' => $this->agentTaskCount,
            'ignored_uuids' => array_keys($this->ignoredUuids),
            'uuids' => array_map(fn (TurnMessageState $state) => $state->value, $this->uuids),
            'background_task_count' => $this->backgroundTaskCount,
            'open_tool_uses' => array_keys($this->openToolUses),
            'result_count' => $this->resultCount,
            'is_replying' => $this->isReplying,
            'is_awaiting_interrupt_result' => $this->isAwaitingInterruptResult,
            'last_activity_at' => $this->lastActivityAt?->toIso8601String(),
            'ended' => $this->ended,
            'failure' => $this->failure === null ? null : [
                'kind' => $this->failure->kind->value,
                'resetsAt' => $this->failure->resetsAt?->toIso8601String(),
                'rateLimitType' => $this->failure->rateLimitType,
            ],
            'rate_limit_resets_at' => $this->rateLimitResetsAt?->toIso8601String(),
            'rate_limit_type' => $this->rateLimitType,
            'session_totals' => $this->sessionTotals,
            'cost_usd' => $this->costUsd,
            'interrupted' => $this->interrupted,
            'runner_exited' => $this->runnerExited,
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public static function fromState(array $state): self
    {
        $tracker = new self((int) $state['grace_seconds'], (bool) ($state['ignores_agent_tasks'] ?? false), (int) ($state['waiting_request_grace_seconds'] ?? 2));
        $tracker->uuids = array_map(fn (string $value) => TurnMessageState::from($value), $state['uuids'] ?? []);
        $tracker->ignoredUuids = array_fill_keys($state['ignored_uuids'] ?? [], true);
        $tracker->backgroundTaskCount = (int) ($state['background_task_count'] ?? 0);
        $tracker->agentTaskCount = (int) ($state['agent_task_count'] ?? 0);
        $tracker->openToolUses = array_fill_keys($state['open_tool_uses'] ?? [], true);
        $tracker->resultCount = (int) ($state['result_count'] ?? 0);
        $tracker->isReplying = (bool) ($state['is_replying'] ?? false);
        $tracker->isAwaitingInterruptResult = (bool) ($state['is_awaiting_interrupt_result'] ?? false);
        $tracker->lastActivityAt = self::parse($state['last_activity_at'] ?? null);
        $tracker->ended = (bool) ($state['ended'] ?? false);
        $failure = $state['failure'] ?? null;
        $tracker->failure = $failure === null ? null : new AccountFailure(
            AccountFailureKind::from($failure['kind']),
            self::parse($failure['resetsAt'] ?? null),
            $failure['rateLimitType'] ?? null,
        );
        $tracker->rateLimitResetsAt = self::parse($state['rate_limit_resets_at'] ?? null);
        $tracker->rateLimitType = $state['rate_limit_type'] ?? null;
        $tracker->sessionTotals = array_map('floatval', $state['session_totals'] ?? []);
        $tracker->costUsd = (float) ($state['cost_usd'] ?? 0.0);
        $tracker->interrupted = (bool) ($state['interrupted'] ?? false);
        $tracker->runnerExited = (bool) ($state['runner_exited'] ?? false);

        return $tracker;
    }

    private static function parse(?string $value): ?CarbonImmutable
    {
        return $value === null ? null : CarbonImmutable::parse($value);
    }

    /**
     * Moves a UUID forward only; unknown UUIDs register at the incoming state.
     *
     * @return array<string, TurnMessageState>
     */
    private function advance(string $uuid, ?TurnMessageState $incoming): array
    {
        if ($uuid === '' || $incoming === null || isset($this->ignoredUuids[$uuid])) {
            return [];
        }

        $current = $this->uuids[$uuid] ?? null;

        if ($current !== null && $this->rank($incoming) <= $this->rank($current)) {
            return [];
        }

        $this->uuids[$uuid] = $incoming;

        return [$uuid => $incoming];
    }

    private function rank(TurnMessageState $state): int
    {
        return match ($state) {
            TurnMessageState::Sent => 0,
            TurnMessageState::Queued => 1,
            TurnMessageState::Started => 2,
            TurnMessageState::Completed, TurnMessageState::Cancelled => 3,
        };
    }

    /**
     * Every end condition except the background task count.
     */
    private function othersSettled(CarbonImmutable $now): bool
    {
        if ($this->resultCount < 1 || $this->isReplying || $this->openToolUses !== [] || $this->lastActivityAt === null) {
            return false;
        }

        foreach ($this->uuids as $state) {
            if ($this->rank($state) < 3) {
                return false;
            }
        }

        $window = $this->isRequestWaiting ? min($this->graceSeconds, $this->waitingRequestGraceSeconds) : $this->graceSeconds;

        return $now >= $this->lastActivityAt->addSeconds($window);
    }

    /** Whether Claude waits for a tool call, a background command, an agent or a workflow. */
    public function hasOpenWork(): bool
    {
        return $this->openToolUses !== [] || $this->backgroundTaskCount > 0 || $this->agentTaskCount > 0;
    }

    /**
     * Background commands hold the turn open; so do Claude's agents and workflows while a request waits, even when
     * they are otherwise ignored.
     */
    private function isHeldOpenByTasks(): bool
    {
        return $this->backgroundTaskCount > 0 || ($this->isRequestWaiting && $this->agentTaskCount > 0);
    }

    private function isWaitingOnBackgroundTask(CarbonImmutable $now): bool
    {
        return $this->isHeldOpenByTasks() && $this->othersSettled($now);
    }

    /**
     * @param  array<string, mixed>  $line
     * @return list<array<string, mixed>>
     */
    private function contentBlocks(array $line, string $blockType): array
    {
        $content = $line['message']['content'] ?? [];

        if (! is_array($content)) {
            return [];
        }

        return array_values(array_filter($content, fn ($block) => is_array($block) && ($block['type'] ?? null) === $blockType));
    }
}
