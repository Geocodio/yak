<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ArmedMergeFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A merge a person asked for, made by Yak with that person's GitHub account once the checks of the pull request pass.
 * It is pinned to `head_sha`; while `head_sha` is null it waits for the next push after `waits_for_push_from`.
 *
 * `armed` waits for the checks. `paused` (a new comment, review or commit came in after it was armed) and `held`
 * (a check failed, changes were requested, the branch conflicts, an approval is still missing once the checks
 * passed) wait for the person. `merged`, `cancelled` and
 * `failed` are final.
 *
 * @property int $id
 * @property int $thread_id
 * @property int $thread_repository_id
 * @property int $user_id
 * @property 'menu'|'thread' $source
 * @property string|null $head_sha
 * @property string|null $waits_for_push_from
 * @property string|null $method
 * @property 'armed'|'paused'|'held'|'merged'|'cancelled'|'failed' $state
 * @property string|null $reason
 * @property array<string, mixed>|null $detail
 * @property bool $waits_for_review Yak's review was part of it at some check, so it merges only once the review is done
 * @property bool $tells_only the person pressed "Tell me when ready": it never merges
 * @property bool|null $keeps_open whether the merge keeps the thread open; null leaves it to `threads.remaining_work`
 * @property CarbonImmutable $armed_at
 * @property CarbonImmutable|null $checked_at
 * @property CarbonImmutable|null $resolved_at
 * @property int|null $resolved_by_user_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class ArmedMerge extends Model
{
    /** @use HasFactory<ArmedMergeFactory> */
    use HasFactory;

    /** The states that still belong to the pull request's menu: Yak waits for the checks or for the person. */
    public const array OPEN_STATES = ['armed', 'paused', 'held'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'detail' => 'array',
            'waits_for_review' => 'boolean',
            'tells_only' => 'boolean',
            'keeps_open' => 'boolean',
            'armed_at' => 'immutable_datetime',
            'checked_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('state', self::OPEN_STATES);
    }

    public function isOpen(): bool
    {
        return in_array($this->state, self::OPEN_STATES, true);
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class);
    }

    /**
     * @return BelongsTo<ThreadRepository, $this>
     */
    public function threadRepository(): BelongsTo
    {
        return $this->belongsTo(ThreadRepository::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
