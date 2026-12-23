<?php

namespace App\Models;

use App\Enums\StepHoldAnswer;
use App\Enums\StepHoldKind;
use App\Support\ToolCallText;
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
 * @property 'writers'|'drivers'|'pending' $answerable_by
 * @property list<int>|null $answerer_ids
 * @property StepHoldAnswer|null $answer
 * @property int|null $answered_by_user_id
 * @property CarbonImmutable|null $answered_at
 * @property int|null $reply_message_id
 * @property string|null $reply_message_uuid
 * @property CarbonImmutable|null $reply_sent_at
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
     * The title people see. A step nobody named has its tool's code name as its title, which reads as words here.
     */
    public function displayTitle(): string
    {
        return $this->title === null || $this->title === $this->tool_name ? ToolCallText::name($this->tool_name) : $this->title;
    }

    /**
     * Whether the thread has a held step nobody has answered yet.
     */
    public static function isOpenIn(?int $threadId): bool
    {
        return $threadId !== null && self::query()->where('thread_id', $threadId)->whereNull('answer')->exists();
    }

    /**
     * The one gate of a thread's held steps. It is closed while a step is open, and while an answered step's reply has
     * not reached Claude; only the message bound to such a step (`$messageUuid`) passes, and only once no step is
     * open. It fails closed: an answered step without a bound message keeps it closed.
     */
    public static function gateClosedFor(?int $threadId, ?string $messageUuid = null): bool
    {
        if ($threadId === null) {
            return false;
        }

        $waiting = self::query()
            ->where('thread_id', $threadId)
            ->where(fn ($query) => $query->whereNull('answer')->orWhere(fn ($unsent) => $unsent
                ->whereIn('answer', StepHoldAnswer::REPLIED_TO_CLAUDE)
                ->whereNull('reply_sent_at')))
            ->get(['answer', 'reply_message_uuid']);

        if ($waiting->isEmpty()) {
            return false;
        }

        if ($messageUuid === null || $waiting->contains(fn (self $hold): bool => $hold->answer === null)) {
            return true;
        }

        return ! $waiting->contains(fn (self $hold): bool => $hold->reply_message_uuid === $messageUuid);
    }

    /**
     * Whether a message answers held steps whose reply has not reached Claude yet.
     */
    public static function isBoundTo(string $messageUuid): bool
    {
        return self::query()->where('reply_message_uuid', $messageUuid)->whereNull('reply_sent_at')->exists();
    }

    /**
     * The steps a message answers reached Claude: called when the message is Started, never before.
     */
    public static function markSentBy(string $messageUuid): void
    {
        self::query()->where('reply_message_uuid', $messageUuid)->whereNull('reply_sent_at')->update(['reply_sent_at' => now()]);
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class);
    }
}
