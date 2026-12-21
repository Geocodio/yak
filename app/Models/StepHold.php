<?php

namespace App\Models;

use App\Enums\StepHoldAnswer;
use App\Enums\StepHoldKind;
use Carbon\CarbonImmutable;
use Database\Factories\StepHoldFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A step Claude was stopped from taking in auto mode, waiting for a person's answer in its thread.
 *
 * @property int $id
 * @property string $public_id
 * @property int $thread_id
 * @property int|null $task_run_id
 * @property int $runner_generation
 * @property string $tool_use_id
 * @property string $tool_name
 * @property array<string, mixed> $tool_input
 * @property StepHoldKind $kind
 * @property string|null $reason
 * @property string|null $title
 * @property string|null $result_said
 * @property string|null $source
 * @property string|null $similar_scope
 * @property 'writers'|'drivers' $answerable_by
 * @property list<int>|null $answerer_ids
 * @property StepHoldAnswer|null $answer
 * @property int|null $answered_by_user_id
 * @property CarbonImmutable|null $answered_at
 * @property int|null $reply_message_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class StepHold extends Model
{
    /** @use HasFactory<StepHoldFactory> */
    use HasFactory;

    use HasUlids;

    protected $guarded = [];

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tool_input' => 'array',
            'answerer_ids' => 'array',
            'kind' => StepHoldKind::class,
            'answer' => StepHoldAnswer::class,
            'answered_at' => 'datetime',
        ];
    }

    /**
     * Whether the thread has a held step nobody has answered yet.
     */
    public static function isOpenIn(?int $threadId): bool
    {
        return $threadId !== null && self::query()->where('thread_id', $threadId)->whereNull('answer')->exists();
    }

    /**
     * Open, or closed by a writer's typed reply that is still being sent. A reply that never finished stops counting
     * after a few minutes, so a crashed send cannot hold the thread for good.
     */
    public static function isOpenOrBeingRepliedIn(?int $threadId): bool
    {
        if ($threadId === null) {
            return false;
        }

        $isWaiting = self::query()
            ->where('thread_id', $threadId)
            ->where(fn ($query) => $query->whereNull('answer')->orWhere(fn ($replying) => $replying
                ->where('answer', StepHoldAnswer::Replied->value)
                ->whereNull('reply_sent_at')
                ->where('answered_at', '>', now()->subMinutes(5))))
            ->exists();

        if ($isWaiting || ! self::query()->where('thread_id', $threadId)->where('answer', StepHoldAnswer::Replied->value)->whereNull('reply_sent_at')->exists()) {
            return $isWaiting;
        }

        // A reply that waits in the queue keeps the steps gated for as long as it waits.
        $thread = Thread::query()->find($threadId);

        return $thread !== null && PendingSteeringMessage::queuedRequestsFor($thread)->whereIn('intent', ['held_step', 'allowed_list'])->exists();
    }

    /**
     * Records that the typed replies of a thread's held steps reached Claude.
     */
    public static function markRepliesSent(int $threadId): void
    {
        self::query()->where('thread_id', $threadId)->where('answer', StepHoldAnswer::Replied->value)->whereNull('reply_sent_at')->update(['reply_sent_at' => now()]);
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class);
    }
}
