<?php

namespace App\Models;

use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Services\Threads\TurnRequester;
use Carbon\CarbonImmutable;
use Database\Factories\AutomationRunFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One run of an automation and what it came to.
 *
 * @property int $id
 * @property int $automation_id
 * @property Automation $automation
 * @property int|null $thread_id
 * @property int $after_turn_id The last turn of the thread when the run joined it; 0 for a run with a thread of its own.
 * @property AutomationRunReason $reason
 * @property AutomationRunState $state
 * @property string|null $headline
 * @property float|null $reading
 * @property int|null $connection_id The connection the reading came from.
 * @property string|null $check_key The check that read it, {@see Automation::checkKey()}.
 * @property string|null $payload
 * @property int|null $script_exit_code How the script step ended, when the card has one and it ran.
 * @property string|null $script_output What the script step printed, cut to its last 16 KB.
 * @property int|null $acts_for_user_id The person in whose name it runs: who turned the automation on, or who tries a draft.
 * @property list<string>|null $allowed_writes The connection tools that write and were allowed when it started.
 * @property string|null $incident_key
 * @property string|null $repository The repository this run works in.
 * @property int|null $automation_version_id The version of the card it ran on.
 * @property int|null $memory_version_seen_id
 * @property int|null $memory_version_saved_id
 * @property string|null $memory_note
 * @property CarbonImmutable|null $asked_at When its turn ended with a question for a person.
 * @property int|null $origin_automation_id The automation whose work caused this run, for runs that an event started.
 * @property int $trigger_depth
 * @property list<int>|null $origin_chain Every automation the chain of work that led to this run came through.
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 */
class AutomationRun extends Model
{
    /** @use HasFactory<AutomationRunFactory> */
    use HasFactory;

    protected $guarded = [];

    /**
     * @return BelongsTo<Automation, $this>
     */
    public function automation(): BelongsTo
    {
        return $this->belongsTo(Automation::class);
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<AutomationVersion, $this>
     */
    public function version(): BelongsTo
    {
        return $this->belongsTo(AutomationVersion::class, 'automation_version_id');
    }

    /**
     * @return BelongsTo<AutomationMemoryVersion, $this>
     */
    public function memorySeen(): BelongsTo
    {
        return $this->belongsTo(AutomationMemoryVersion::class, 'memory_version_seen_id');
    }

    /**
     * @return BelongsTo<AutomationMemoryVersion, $this>
     */
    public function memorySaved(): BelongsTo
    {
        return $this->belongsTo(AutomationMemoryVersion::class, 'memory_version_saved_id');
    }

    /**
     * The threads this run started with `start_thread`.
     *
     * @return HasMany<Thread, $this>
     */
    public function startedThreads(): HasMany
    {
        return $this->hasMany(Thread::class, 'started_by_run_id')->withoutGlobalScopes();
    }

    /**
     * @return HasMany<AutomationDraft, $this>
     */
    public function drafts(): HasMany
    {
        return $this->hasMany(AutomationDraft::class);
    }

    /**
     * @return HasMany<AutomationEffect, $this>
     */
    public function effects(): HasMany
    {
        return $this->hasMany(AutomationEffect::class);
    }

    /**
     * @return HasMany<AutomationReading, $this>
     */
    public function readings(): HasMany
    {
        return $this->hasMany(AutomationReading::class);
    }

    /**
     * The writes that were allowed when the run started and still are. A change during the run only takes away.
     *
     * @return list<string>
     */
    public function allowedWrites(): array
    {
        return array_values(array_intersect($this->allowed_writes ?? [], $this->automation->allowed_writes));
    }

    /**
     * The send key of the message that starts the run. The turn that takes the message keeps the key.
     */
    public function sendKey(): string
    {
        return "auto-{$this->automation_id}-{$this->id}";
    }

    /**
     * The run whose message has this send key.
     */
    public static function ofSendKey(?string $sendKey): ?self
    {
        $run = preg_match('/^auto-\d+-(\d+)$/', (string) $sendKey, $match) === 1 ? self::query()->find((int) $match[1]) : null;

        return $run?->sendKey() === $sendKey ? $run : null;
    }

    /**
     * Whether the turn is the first turn of the run or a later one. A run that joins an open thread begins with the
     * turn that takes its message, and a run with a thread of its own with the first turn that no person asked for: a
     * turn before that is somebody else's, also when it began after the run was queued.
     */
    public function hasBegunBy(TaskRun $turn): bool
    {
        $isOwnThread = (int) $this->after_turn_id === 0;

        return ($isOwnThread && TurnRequester::personsRequest($turn) === null) || ThreadTurnMessage::query()
            ->where(...($isOwnThread ? ['source', PendingSteeringMessage::AUTOMATION_SOURCE] : ['send_key', $this->sendKey()]))
            ->whereIn('task_run_id', TaskRun::query()->where('thread_id', $turn->thread_id)->where('id', '<=', $turn->id)->select('id'))
            ->exists();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reason' => AutomationRunReason::class,
            'state' => AutomationRunState::class,
            'reading' => 'float',
            'allowed_writes' => 'array',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'asked_at' => 'immutable_datetime',
            'trigger_depth' => 'integer',
            'script_exit_code' => 'integer',
            'origin_chain' => 'array',
        ];
    }
}
