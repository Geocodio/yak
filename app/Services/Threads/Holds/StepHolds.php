<?php

namespace App\Services\Threads\Holds;

use App\Enums\StepHoldAnswer;
use App\Enums\StepHoldKind;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadEventPublisher;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Steps Claude was stopped from taking, stored once per tool use and shown to the thread's people until answered.
 */
class StepHolds
{
    public function __construct(private readonly ThreadEventPublisher $publisher) {}

    /**
     * Stores one `held` runner line. A tool use that is already stored changes nothing.
     *
     * @param  array<string, mixed>  $line
     */
    public function open(Thread $thread, ?TaskRun $run, array $line): ?StepHold
    {
        $toolUseId = is_string($line['toolUseId'] ?? null) ? Str::limit($line['toolUseId'], 255, '') : null;
        $toolName = is_string($line['toolName'] ?? null) ? Str::limit($line['toolName'], 255, '') : null;

        if (! is_string($toolUseId) || $toolUseId === '' || ! is_string($toolName) || $toolName === '') {
            return null;
        }

        $input = is_array($line['input'] ?? null) ? $line['input'] : [];
        $description = $input['description'] ?? null;
        $reason = $line['reason'] ?? null;

        $hold = StepHold::query()->firstOrCreate(
            ['thread_id' => $thread->id, 'tool_use_id' => $toolUseId],
            [
                'task_run_id' => $run?->id,
                'runner_generation' => $thread->runner_generation,
                'tool_name' => $toolName,
                'tool_input' => $input,
                'kind' => self::kindFor($line['reasonType'] ?? null, $line['approvable'] ?? null),
                'reason' => is_string($reason) && $reason !== '' ? $reason : null,
                'title' => is_string($description) && trim($description) !== '' ? Str::limit(trim($description), 255, '') : $toolName,
            ],
        );

        if ($hold->wasRecentlyCreated) {
            $this->emit($thread->id, true);

            return $hold;
        }

        return null;
    }

    /**
     * @return Collection<int, StepHold>
     */
    public function openFor(Thread $thread): Collection
    {
        return StepHold::query()->where('thread_id', $thread->id)->whereNull('answer')->orderBy('id')->get();
    }

    /**
     * Closes every open hold of the thread with one answer and returns how many closed.
     */
    public function closeAll(Thread $thread, StepHoldAnswer $answer, ?User $by, ?int $replyMessageId): int
    {
        $closed = StepHold::query()->where('thread_id', $thread->id)->whereNull('answer')->update([
            'answer' => $answer->value,
            'answered_by_user_id' => $by?->id,
            'answered_at' => now(),
            'reply_message_id' => $replyMessageId,
        ]);

        if ($closed > 0) {
            $this->emit($thread->id, false);
        }

        return $closed;
    }

    private static function kindFor(mixed $reasonType, mixed $approvable): StepHoldKind
    {
        return match (true) {
            $reasonType === 'safetyCheck' && $approvable === true => StepHoldKind::SafetyCheck,
            $reasonType === 'safetyCheck', $reasonType === 'rule' => StepHoldKind::Blocked,
            default => StepHoldKind::Held,
        };
    }

    private function emit(int $threadId, bool $isOpen): void
    {
        // After the surrounding transaction commits, so a client reloading on the event sees the change.
        DB::afterCommit(function () use ($threadId, $isOpen): void {
            try {
                $this->publisher->append($threadId, 'hold', ['open' => $isOpen]);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }
}
