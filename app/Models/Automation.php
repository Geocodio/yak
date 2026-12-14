<?php

namespace App\Models;

use App\DataTransferObjects\ResolvedAccount;
use App\Enums\AutomationTrigger;
use App\Models\Concerns\HasPublicId;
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
    protected $attributes = ['daily_limit' => 4, 'is_active' => false, 'is_draft' => true];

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
     */
    public function resolveAccount(ClaudeAccountResolver $accounts, ?User $person): ResolvedAccount
    {
        $repository = $this->repository ?? Repository::WORKSPACE_SLUG;

        if ($this->is_private) {
            return $accounts->forNewThread($person, $repository, $this->claude_account_id, $this->model, $this->effort);
        }

        $chosen = $accounts->forNewThread(null, $repository, $this->claude_account_id, $this->model, $this->effort);

        return $this->claude_account_id !== null && $chosen->account?->id === $this->claude_account_id
            ? $chosen
            : $accounts->forNewThread(null, $repository, $accounts->sharedAccountFor($repository)?->id, $this->model, $this->effort);
    }

    /**
     * What a card shows of the automation, as one short key. A person agrees to exactly what they saw, so a click that
     * sends an older key is refused.
     */
    public function revision(): string
    {
        return sha1((string) json_encode($this->only(['name', 'prompt', 'trigger', 'schedule', 'timezone', 'check', 'repository', 'claude_account_id', 'model', 'effort', 'tell_user_ids', 'daily_limit', 'allowed_writes', 'is_private'])));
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
     * @return HasMany<AutomationRun, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(AutomationRun::class);
    }

    /**
     * What the person who turned the automation on agreed to. A change of any of these by somebody else switches it off.
     *
     * @var list<string>
     */
    public const CONSENT_COLUMNS = ['prompt', 'repository', 'claude_account_id', 'check', 'trigger', 'allowed_writes'];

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
        ];
    }
}
