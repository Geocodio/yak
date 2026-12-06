<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ThreadCommentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A remark one person left for the team in a thread. It is never a request: Claude reads it as context at the start
 * of its next turn (`delivered_task_run_id` records which run received it) and does not act on it.
 *
 * @property int $id
 * @property int $thread_id
 * @property int|null $author_user_id
 * @property string $author_name
 * @property string $body
 * @property list<int> $mentions
 * @property string|null $send_key
 * @property int|null $event_sequence
 * @property int|null $delivered_task_run_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class ThreadComment extends Model
{
    /** @use HasFactory<ThreadCommentFactory> */
    use HasFactory;

    protected $fillable = [
        'thread_id',
        'author_user_id',
        'author_name',
        'body',
        'mentions',
        'send_key',
        'event_sequence',
        'delivered_task_run_id',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'mentions' => '[]',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'mentions' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_user_id');
    }

    /**
     * @return BelongsTo<TaskRun, $this>
     */
    public function deliveredRun(): BelongsTo
    {
        return $this->belongsTo(TaskRun::class, 'delivered_task_run_id');
    }
}
