<?php

namespace App\Models;

use App\DataTransferObjects\ResolvedAccount;
use App\Enums\AutomationRunState;
use App\Enums\AutomationTrigger;
use App\Enums\BuiltInAutomation;
use App\Enums\RepositoryMode;
use App\Enums\StartMode;
use App\Models\Concerns\HasPublicId;
use App\Services\Automations\AutomationVersions;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use Carbon\CarbonImmutable;
use Database\Factories\AutomationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;

/**
 * A prompt that Yak runs by itself: on a schedule, when another tool calls, or when a checked number matches a rule.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name
 * @property string $prompt
 * @property AutomationTrigger $trigger
 * @property array{every: 'hour'|'day'|'weekday'|'week'|'month', at?: string, daysOfWeek?: list<int>, dayOfWeek?: int, dayOfMonth?: int}|null $schedule
 * @property string|null $timezone
 * @property string|null $call_token_hash
 * @property array<string, mixed>|null $check
 * @property string|null $repository
 * @property int|null $claude_account_id
 * @property string|null $model
 * @property string|null $effort
 * @property list<int> $tell_user_ids
 * @property list<string> $allowed_writes
 * @property int $daily_limit
 * @property bool $is_active
 * @property bool $is_draft
 * @property bool $is_private The choice of its person. Private: only they see it and its threads, on any account of theirs or a shared one. Otherwise it is for the team, and runs only on a shared account.
 * @property string|null $paused_reason
 * @property CarbonImmutable|null $next_run_at
 * @property array<string, mixed>|null $check_state
 * @property string|null $built_in A {@see BuiltInAutomation} value for the automations that Yak ships.
 * @property RepositoryMode $repository_mode
 * @property list<string>|null $repositories
 * @property array<string, string>|null $repository_notes Note per repository slug.
 * @property array<string, mixed>|null $guardrails Overrides of the team defaults, within the ceilings.
 * @property array<string, string>|null $outcomes Outcome kind to by_itself, draft or never.
 * @property StartMode $start_mode
 * @property list<array{step: string, settings?: array<string, mixed>}>|null $steps
 * @property array{kinds?: list<string>, batch?: string, filters?: array<string, mixed>}|null $event_trigger
 * @property array<string, mixed>|null $proposal
 * @property int $events_dropped Events thrown away since the digest last reported them: too old, over the cap, or refused for depth.
 * @property int|null $current_version_id
 * @property int|null $consented_version_id
 * @property CarbonImmutable|null $last_attended_at
 * @property CarbonImmutable|null $resumed_at
 * @property list<int>|null $excluded_repository_ids The repositories a built-in automation leaves out; it works in all others.
 * @property int|null $thread_id
 * @property int|null $created_by_user_id
 * @property User|null $createdBy
 */
class Automation extends Model
{
    /** @use HasFactory<AutomationFactory> */
    use HasFactory, HasPublicId;

    protected $guarded = [];

    /** @var list<string> */
    protected $hidden = ['call_token_hash'];

    /** @var array<string, mixed> */
    protected $attributes = ['daily_limit' => 4, 'is_active' => false, 'is_draft' => true, 'repository_mode' => 'one', 'start_mode' => 'draft', 'tell_user_ids' => '[]', 'allowed_writes' => '[]'];

    protected static function booted(): void
    {
        static::saving(function (self $automation): void {
            // Nobody else may open what a private automation makes, so nobody else is told.
            if ($automation->is_private && $automation->created_by_user_id !== null) {
                $automation->tell_user_ids = [$automation->created_by_user_id];
            }
        });
    }

    /**
     * The account and model of its next run. One for the team never falls back to an account of a person.
     *
     * @param  User|null  $person  who it acts for
     * @param  string|null  $repository  the repository the thread works in, whose account routes apply; the card's own one when none is given
     */
    public function resolveAccount(ClaudeAccountResolver $accounts, ?User $person, ?string $repository = null): ResolvedAccount
    {
        $repository ??= $this->repository ?? Repository::WORKSPACE_SLUG;

        if ($this->is_private) {
            return $accounts->forNewThread($person, $repository, $this->claude_account_id, $this->model, $this->effort);
        }

        // Without a person only a shared account can come back, also when the one of the automation is a person's.
        return $accounts->forNewThread(null, $repository, $this->claude_account_id, $this->model, $this->effort);
    }

    /**
     * How it starts threads: the stricter of its start mode and the level it keeps for threads among the other outcomes.
     */
    public function threadStartMode(): StartMode
    {
        $level = StartMode::tryFrom((string) ($this->outcomes['threads'] ?? '')) ?? $this->start_mode;
        $order = [StartMode::ByItself, StartMode::Draft, StartMode::Never];

        return array_search($level, $order, true) > array_search($this->start_mode, $order, true) ? $level : $this->start_mode;
    }

    /**
     * What a card shows of the automation, as one short key: the card hash of its current version, and for a draft also
     * what was proposed. A person agrees to exactly what they saw, so a click that sends an older key is refused.
     */
    public function revision(): string
    {
        $hash = app(AutomationVersions::class)->cardHash($this);

        return $this->is_draft && $this->proposal !== null ? sha1($hash . json_encode($this->proposal)) : $hash;
    }

    /**
     * Which number the check reads, and by which rule, as one short key. Readings with another key belong to an earlier check.
     */
    public function checkKey(): ?string
    {
        return $this->check === null ? null : sha1((string) json_encode(Arr::sortRecursive($this->check)));
    }

    /**
     * A reading as a run keeps it: the number, the connection it came from and the check that read it.
     *
     * @return array{reading: float|null, connection_id: int|null, check_key: string|null}
     */
    public function readingColumns(?float $reading): array
    {
        return ['reading' => $reading, 'connection_id' => $reading === null ? null : (int) ($this->check['connectionId'] ?? 0), 'check_key' => $reading === null ? null : $this->checkKey()];
    }

    /**
     * Whether a run turned it off because its work is done, with its headline as the reason. Nobody has to act on that.
     */
    public function hasFinishedItself(): bool
    {
        return ! $this->is_active && $this->paused_reason !== null
            && $this->runs()->where('state', AutomationRunState::Result)->where('headline', $this->paused_reason)->exists();
    }

    /**
     * @return HasMany<AutomationRun, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(AutomationRun::class);
    }

    /**
     * @return HasMany<AutomationVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(AutomationVersion::class);
    }

    /**
     * @return BelongsTo<AutomationVersion, $this>
     */
    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(AutomationVersion::class, 'current_version_id');
    }

    /**
     * @return BelongsTo<AutomationVersion, $this>
     */
    public function consentedVersion(): BelongsTo
    {
        return $this->belongsTo(AutomationVersion::class, 'consented_version_id');
    }

    /**
     * @return HasMany<AutomationMemoryVersion, $this>
     */
    public function memoryVersions(): HasMany
    {
        return $this->hasMany(AutomationMemoryVersion::class);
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
     * @return HasMany<AutomationEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(AutomationEvent::class);
    }

    /**
     * @return HasMany<AutomationSuggestion, $this>
     */
    public function suggestions(): HasMany
    {
        return $this->hasMany(AutomationSuggestion::class);
    }

    /**
     * @return HasMany<AutomationReading, $this>
     */
    public function readings(): HasMany
    {
        return $this->hasMany(AutomationReading::class);
    }

    /**
     * What the person who turned the automation on agreed to. A change of any of these by somebody else switches it off.
     * Loosening of the other limits does too: see {@see AutomationVersions::LOOSENING_COLUMNS}.
     *
     * @var list<string>
     */
    public const CONSENT_COLUMNS = ['prompt', 'repository', 'repository_notes', 'claude_account_id', 'check', 'trigger'];

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'trigger' => AutomationTrigger::class,
            'schedule' => 'array',
            'check' => 'array',
            'check_state' => 'array',
            'tell_user_ids' => 'array',
            'allowed_writes' => 'array',
            'daily_limit' => 'integer',
            'is_active' => 'boolean',
            'is_draft' => 'boolean',
            'is_private' => 'boolean',
            'next_run_at' => 'immutable_datetime',
            'repository_mode' => RepositoryMode::class,
            'repositories' => 'array',
            'repository_notes' => 'array',
            'guardrails' => 'array',
            'outcomes' => 'array',
            'start_mode' => StartMode::class,
            'steps' => 'array',
            'event_trigger' => 'array',
            'proposal' => 'array',
            'last_attended_at' => 'immutable_datetime',
            'resumed_at' => 'immutable_datetime',
            'excluded_repository_ids' => 'array',
        ];
    }
}
