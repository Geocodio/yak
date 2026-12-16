<?php

namespace App\Models;

use App\Enums\StackThreadMessageKind;
use App\Models\Concerns\RecordsThreadStates;
use Carbon\CarbonImmutable;
use Database\Factories\StackThreadMessageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One piece of traffic inside a stack: the delivery queue, the panel log and
 * the throttle audit. A result waiting to be batched has `queued_at` set.
 *
 * @property int $id
 * @property int $root_thread_id
 * @property int $from_thread_id
 * @property int $to_thread_id
 * @property ?int $from_user_id
 * @property ?int $task_run_id The turn that a result or a failure is about
 * @property-read ?TaskRun $turn
 * @property StackThreadMessageKind $kind
 * @property string $text
 * @property string|null $branch
 * @property CarbonImmutable|null $queued_at
 * @property CarbonImmutable|null $delivered_at
 * @property CarbonImmutable|null $created_at
 */
class StackThreadMessage extends Model
{
    /** @use HasFactory<StackThreadMessageFactory> */
    use HasFactory;

    use RecordsThreadStates;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => StackThreadMessageKind::class,
            'queued_at' => 'immutable_datetime',
            'delivered_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function root(): BelongsTo
    {
        return $this->belongsTo(Thread::class, 'root_thread_id')->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function from(): BelongsTo
    {
        return $this->belongsTo(Thread::class, 'from_thread_id')->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function to(): BelongsTo
    {
        return $this->belongsTo(Thread::class, 'to_thread_id')->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<TaskRun, $this>
     */
    public function turn(): BelongsTo
    {
        return $this->belongsTo(TaskRun::class, 'task_run_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function fromUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'from_user_id');
    }

    protected function threadIdForStates(): ?int
    {
        return $this->root_thread_id;
    }
}
