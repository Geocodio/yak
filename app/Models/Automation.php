<?php

namespace App\Models;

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
 * @property array{every: 'hour'|'day'|'weekday'|'week'|'month', at?: string, dayOfWeek?: int, dayOfMonth?: int}|null $schedule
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
 * @property bool $is_private It runs on a personal account, so others see only its name and its switch. It stays set when that account is removed.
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
            if (! $automation->exists || $automation->isDirty(['claude_account_id', 'created_by_user_id', 'repository'])) {
                $automation->is_private = $automation->runsOnPersonalAccount();
            }
        });
    }

    private function runsOnPersonalAccount(): bool
    {
        return app(ClaudeAccountResolver::class)->isPersonal(User::query()->find($this->created_by_user_id), $this->repository ?? Repository::WORKSPACE_SLUG, $this->claude_account_id);
    }

    /**
     * Call it after anything that decides on which account an automation runs: a default, a choice for a repository, or
     * an account that is gone. What runs on a personal account from now on is private at once, not only after its next run.
     *
     * @param  int|null  $userId  the person the automations act for; null means everybody
     */
    public static function closeThoseOnPersonalAccounts(?int $userId): void
    {
        self::query()->whereNotNull('created_by_user_id')->where('is_private', false)
            ->when($userId !== null, fn ($query) => $query->where('created_by_user_id', $userId))->get()
            ->filter(fn (self $automation): bool => $automation->runsOnPersonalAccount())
            ->each(fn (self $automation) => $automation->forceFill(['is_private' => true])->save());
    }

    /**
     * What a card shows of the automation, as one short key. A person agrees to exactly what they saw, so a click that
     * sends an older key is refused.
     */
    public function revision(): string
    {
        return sha1((string) json_encode($this->only(['name', 'prompt', 'trigger', 'schedule', 'timezone', 'check', 'repository', 'claude_account_id', 'model', 'effort', 'tell_user_ids', 'daily_limit', 'allowed_writes'])));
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
