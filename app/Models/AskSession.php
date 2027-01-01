<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One running Claude behind a person's conversation. The conversation outlives it: after a pause or a change of account
 * a new session starts with the text of the last days.
 *
 * @property int $id
 * @property int|null $user_id Null after the person was deleted.
 * @property int|null $claude_account_id
 * @property string $room The container it runs in.
 * @property string $model
 * @property float $cost_usd What Claude reported for the session so far.
 * @property int|null $ask_message_id
 * @property array{0: int, 1: int}|null $finished_line Generation and sequence of the last result line that was saved.
 * @property CarbonImmutable $last_used_at
 * @property CarbonImmutable|null $opened_at Null while the session is being made.
 * @property int $known_thread_id The newest thread of the conversation that Claude heard about.
 * @property string|null $review_key Set on a session that answers review questions: a hash of what it was told about the pull request.
 * @property string|null $review_head_sha The commit of the pull request that the sandbox of its tools must hold.
 * @property CarbonImmutable|null $ended_at
 * @property CarbonImmutable $created_at
 * @property-read ClaudeAccount|null $claudeAccount
 * @property-read User|null $user
 */
class AskSession extends Model
{
    private const string CHANNEL_PREFIX = 'asks:';

    protected $attributes = ['known_thread_id' => 0];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'cost_usd' => 'float',
            'finished_line' => 'array',
            'last_used_at' => 'immutable_datetime',
            'opened_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function channel(): string
    {
        return self::CHANNEL_PREFIX . $this->id;
    }

    public static function idOf(string $channel): ?int
    {
        return preg_match('/^asks:(\d+)$/', $channel, $matches) === 1 ? (int) $matches[1] : null;
    }

    /** The name the auth proxy keeps the session's placeholder under. */
    public function placeholderSubject(): string
    {
        return 'ask:' . $this->id;
    }

    /** The system user the session runs as, inside the 65536 ids of a container. Two live sessions never share one. */
    public function systemUserId(): int
    {
        return 20000 + $this->id % 40000;
    }

    public function homeDirectory(): string
    {
        return '/ask/' . $this->systemUserId();
    }

    /**
     * @param  Builder<AskSession>  $query
     * @return Builder<AskSession>
     */
    public function scopeLive(Builder $query): Builder
    {
        return $query->whereNull('ended_at');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<ClaudeAccount, $this> */
    public function claudeAccount(): BelongsTo
    {
        return $this->belongsTo(ClaudeAccount::class);
    }
}
