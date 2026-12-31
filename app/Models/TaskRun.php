<?php

namespace App\Models;

use App\Enums\TaskRunKind;
use App\Enums\TaskRunOutcome;
use App\Enums\TurnState;
use App\Models\Concerns\RecordsThreadStates;
use App\Models\Scopes\VisibleTaskRunScope;
use Carbon\CarbonImmutable;
use Database\Factories\TaskRunFactory;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row per agent invocation: the timing of every stage, what the CLI
 * reported (cost, turns, tokens), what the agent did (tool calls, commits)
 * and how it ended. Written by RunRecorder; the task row keeps lifetime
 * totals, this keeps the per-run breakdown that those totals lose.
 *
 * @property TaskRunKind $kind
 * @property TaskRunOutcome|null $outcome
 * @property TurnState $turn_state
 * @property int|null $claude_account_id
 * @property CarbonImmutable|null $account_slot_held_at
 * @property CarbonImmutable|null $oneshot_heartbeat_at
 * @property CarbonImmutable|null $oneshot_deadline_at
 * @property CarbonImmutable|null $dispatched_at
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $agent_started_at
 * @property CarbonImmutable|null $agent_finished_at
 * @property CarbonImmutable|null $finished_at
 * @property array<string, int>|null $stages
 * @property bool $warm_sandbox_adopted
 * @property array<string, array<string, int|float>>|null $model_usage
 * @property array<string, array<string, array{input: int, output: int, cache_read: int, cache_creation: int}>>|null $part_usage
 * @property string|null $effort
 * @property array<string, array{calls: int, errors: int, ms: int}>|null $tool_breakdown
 * @property array<string, int>|null $api_retry_breakdown
 * @property array<string, mixed>|null $last_result_event
 * @property list<array{at: string, limitBytes: int, usedBytes: ?int, action: 'restarted'|'raised'|'stopped'|'warned', raisedLimit: ?string, top: list<array{command: string, count: int, rssBytes: int}>}>|null $oom_events
 * @property list<array{at: string, error: string}>|null $runner_errors
 * @property array{category: string, summary: string, detail: string}|null $runner_failure
 * @property array{cause: string, since: string, waits: int, retryAt: ?string}|null $claude_wait Set from the moment Claude could not be reached until it writes again; `cause` is a ClaudeApiError or `reconnected`, `retryAt` is null once the try has started.
 * @property list<string>|null $yak_notes The `system` notes in front of the prompt, which leave no message of their own.
 * @property int|null $automation_run_id The run of an automation whose thread this turn belongs to.
 * @property CarbonImmutable|null $completion_dispatched_at
 * @property CarbonImmutable|null $child_outcome_recorded_at
 * @property CarbonImmutable|null $saving_since When the turn ended, while its changes still wait to be stored and pushed.
 */
#[ScopedBy(VisibleTaskRunScope::class)]
class TaskRun extends Model
{
    /** @use HasFactory<TaskRunFactory> */
    use HasFactory;

    use RecordsThreadStates;

    protected $guarded = [];

    /** @var array<string, mixed> */
    protected $attributes = ['turn_state' => 'pending'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => TaskRunKind::class,
            'outcome' => TaskRunOutcome::class,
            'turn_state' => TurnState::class,
            'account_slot_held_at' => 'immutable_datetime',
            'oneshot_heartbeat_at' => 'immutable_datetime',
            'oneshot_deadline_at' => 'immutable_datetime',
            'completion_event_emitted_at' => 'datetime',
            'child_outcome_recorded_at' => 'datetime',
            'resumed' => 'boolean',
            'stale_session_retry' => 'boolean',
            'warm_sandbox_adopted' => 'boolean',
            'synthesized_result' => 'boolean',
            'dispatched_at' => 'datetime',
            'started_at' => 'datetime',
            'agent_started_at' => 'datetime',
            'agent_finished_at' => 'datetime',
            'finished_at' => 'datetime',
            'stages' => 'json',
            'model_usage' => 'json',
            'part_usage' => 'json',
            'tool_breakdown' => 'json',
            'api_retry_breakdown' => 'json',
            'last_result_event' => 'array',
            'oom_events' => 'array',
            'runner_errors' => 'array',
            'runner_failure' => 'array',
            'claude_wait' => 'array',
            'yak_notes' => 'array',
            'completion_dispatched_at' => 'datetime',
            'saving_since' => 'datetime',
            'cost_usd' => 'decimal:4',
            'recorded_cost_usd' => 'decimal:4',
        ];
    }

    /**
     * Whether the turn ended without doing its work: its runner stopped, or Claude's last line is an error, for example
     * of the API. Such a line ends the turn like any answer, so the turn's state alone does not say it.
     */
    public function endedInError(): bool
    {
        return $this->turn_state === TurnState::Failed
            || ($this->turn_state === TurnState::Completed && is_array($this->last_result_event) && ($this->last_result_event['is_error'] ?? false) === true);
    }

    /**
     * @return BelongsTo<YakTask, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(YakTask::class, 'yak_task_id');
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class);
    }

    /**
     * @return BelongsTo<ClaudeAccount, $this>
     */
    public function claudeAccount(): BelongsTo
    {
        return $this->belongsTo(ClaudeAccount::class);
    }

    /**
     * The person whose message started the turn; null for unattended work.
     *
     * @return BelongsTo<User, $this>
     */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_user_id');
    }

    /** Whether a person ended this turn with Stop. */
    public function wasStoppedByPerson(): bool
    {
        return $this->turn_state === TurnState::Interrupted && $this->stopped_by_user_id !== null;
    }

    /**
     * The person who stopped the turn; null when it ended another way.
     *
     * @return BelongsTo<User, $this>
     */
    public function stoppedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'stopped_by_user_id');
    }

    /**
     * @return list<string>
     */
    protected function threadStateColumns(): array
    {
        return ['turn_state'];
    }
}
