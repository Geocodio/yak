<?php

namespace App\Models;

use App\Enums\AutomationTrigger;
use App\Models\Concerns\HasPublicId;
use Carbon\CarbonImmutable;
use Database\Factories\AutomationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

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
 * @property string|null $paused_reason
 * @property CarbonImmutable|null $next_run_at
 * @property array<string, mixed>|null $check_state
 * @property int|null $thread_id
 * @property int|null $created_by_user_id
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
            'next_run_at' => 'immutable_datetime',
        ];
    }
}
