<?php

namespace App\Services\Threads\Holds;

use App\Enums\NotificationType;
use App\Enums\StepHoldAnswer;
use App\Enums\StepHoldKind;
use App\Jobs\SendNotificationJob;
use App\Models\PendingSteeringMessage;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadAllowance;
use App\Models\User;
use App\Services\Push\PushEvent;
use App\Services\Push\PushRecipients;
use App\Services\Push\ThreadPush;
use App\Services\Threads\ThreadEventPublisher;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Steps Claude was stopped from taking, stored once per tool use and shown to the thread's people until answered.
 */
class StepHolds
{
    /** The intent of the message an answer button sends. */
    public const string ANSWER_INTENT = 'held_step';

    /** Characters, so that text of four bytes each still fits the column's 65,535 bytes. */
    private const int REASON_LIMIT = 10000;

    public function __construct(private readonly ThreadEventPublisher $publisher) {}

    /**
     * Stores one `held` runner line. A tool use that is already stored changes nothing.
     *
     * @param  array<string, mixed>  $line
     */
    public function open(Thread $thread, ?TaskRun $run, array $line): ?StepHold
    {
        $toolUseId = is_string($line['toolUseId'] ?? null) ? mb_substr($line['toolUseId'], 0, 255) : null;
        $toolName = is_string($line['toolName'] ?? null) ? mb_substr($line['toolName'], 0, 255) : null;

        if (! is_string($toolUseId) || $toolUseId === '' || ! is_string($toolName) || $toolName === '') {
            return null;
        }

        $input = is_array($line['input'] ?? null) ? $line['input'] : [];
        // The description of a built-in tool names the step; that of a connected service's tool is content, such as an issue's text.
        $description = str_starts_with($toolName, 'mcp__') ? null : ($input['description'] ?? null);
        $reason = $line['reason'] ?? null;

        $kind = self::kindFor($line['reasonType'] ?? null);
        // Nobody can allow a step a deny rule stopped, so it is closed from the start and only shown.
        $isSkipped = ! $kind->canBeAnswered();

        $hold = StepHold::query()->firstOrCreate(
            ['thread_id' => $thread->id, 'tool_use_id' => $toolUseId],
            [
                'task_run_id' => $run?->id,
                'runner_generation' => $thread->runner_generation,
                'tool_name' => $toolName,
                'tool_input' => $input,
                'kind' => $kind,
                ...HoldAnswerers::forNewHold($thread),
                'reason' => is_string($reason) && $reason !== '' ? mb_substr($reason, 0, self::REASON_LIMIT) : null,
                'title' => is_string($description) && trim($description) !== '' ? mb_substr(trim($description), 0, 255) : $toolName,
                ...($isSkipped ? ['answer' => StepHoldAnswer::Skipped, 'answered_at' => now()] : []),
            ],
        );

        if ($hold->wasRecentlyCreated) {
            $this->emit($thread->id, ! $isSkipped);

            if (! $isSkipped) {
                HoldAnswerers::refreshSoon($thread);

                if (! $this->hasOtherOpenHold($hold)) {
                    $this->notify($thread, $hold);
                }
            }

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
    public function closeAll(Thread $thread, StepHoldAnswer $answer, ?User $by, ?int $replyMessageId, ?string $replyMessageUuid = null): int
    {
        $closed = StepHold::query()->where('thread_id', $thread->id)->whereNull('answer')->update([
            'answer' => $answer->value,
            'answered_by_user_id' => $by?->id,
            'answered_at' => now(),
            'reply_message_id' => $replyMessageId,
            'reply_message_uuid' => $replyMessageUuid,
        ]);

        if ($closed > 0) {
            $this->emit($thread->id, false);
        }

        return $closed;
    }

    /**
     * Closes the thread's open holds under a row lock and returns the ids it closed. It closes nothing when one of them
     * is not among the steps the person was shown.
     *
     * @param  list<string>  $shownIds  public ids
     * @return list<int>
     */
    public function closeOpen(Thread $thread, StepHoldAnswer $answer, ?User $by, string $replyMessageUuid, array $shownIds): array
    {
        return DB::transaction(function () use ($thread, $answer, $by, $replyMessageUuid, $shownIds): array {
            $open = StepHold::query()->where('thread_id', $thread->id)->whereNull('answer')->lockForUpdate()->pluck('public_id', 'id');
            $ids = $open->diff($shownIds)->isEmpty() ? $open->keys()->map(intval(...))->all() : [];

            if ($ids !== []) {
                StepHold::query()->whereIn('id', $ids)->update(['answer' => $answer->value, 'answered_by_user_id' => $by?->id, 'answered_at' => now(), 'reply_message_uuid' => $replyMessageUuid]);
                $this->emit($thread->id, false);
            }

            return array_values($ids);
        });
    }

    /**
     * Opens holds again whose answer never reached Claude (it failed, was withdrawn, or its author may no longer
     * answer), so a person answers them anew.
     *
     * @param  list<int>  $ids
     */
    public function reopen(Thread $thread, array $ids): void
    {
        if ($ids !== []) {
            StepHold::query()->whereIn('id', $ids)->whereNull('reply_sent_at')->update(['answer' => null, 'answered_by_user_id' => null, 'answered_at' => null, 'reply_message_uuid' => null]);
            $this->emit($thread->id, true);
        }
    }

    /**
     * Opens again the steps a message answers that has not reached Claude. An answer Claude never got allowed nothing,
     * so the allowance it gave goes too.
     */
    public function reopenBoundTo(int $threadId, string $messageUuid): void
    {
        $ids = StepHold::query()->where('thread_id', $threadId)->where('reply_message_uuid', $messageUuid)->whereNull('reply_sent_at')->pluck('id')->all();

        if ($ids !== []) {
            ThreadAllowance::query()->whereIn('step_hold_id', $ids)->delete();
            StepHold::query()->whereIn('id', $ids)->update(['answer' => null, 'answered_by_user_id' => null, 'answered_at' => null, 'reply_message_uuid' => null]);
            $this->unbindMessages([$messageUuid]);
            $this->emit($threadId, true);
        }
    }

    /**
     * A queued message whose steps no longer wait on it: an answer button's message (Go on, Don't do that) answers
     * nothing any more and is withdrawn; a typed reply stays as an ordinary request behind the gate.
     *
     * @param  list<string>  $uuids
     */
    private function unbindMessages(array $uuids): void
    {
        if ($uuids === []) {
            return;
        }

        $messages = PendingSteeringMessage::query()->whereIn('uuid', $uuids)->whereNotNull('answers_hold_ids')->get();
        $messages->filter(fn (PendingSteeringMessage $message): bool => $message->intent === self::ANSWER_INTENT)->each(fn (PendingSteeringMessage $message) => $message->withdraw());
        PendingSteeringMessage::query()->whereIn('id', $messages->reject(fn (PendingSteeringMessage $message): bool => $message->intent === self::ANSWER_INTENT)->pluck('id'))->update(['answers_hold_ids' => null]);
    }

    private function hasOtherOpenHold(StepHold $hold): bool
    {
        return StepHold::query()
            ->where('thread_id', $hold->thread_id)
            ->where('task_run_id', $hold->task_run_id)
            ->whereNull('answer')
            ->whereKeyNot($hold->id)
            ->exists();
    }

    private function notify(Thread $thread, StepHold $hold): void
    {
        $title = $hold->displayTitle();

        // After the surrounding transaction commits, and with the title as it is now: the agent may describe the step later.
        DB::afterCommit(function () use ($thread, $title): void {
            try {
                $task = $thread->headTask();

                if ($task !== null) {
                    SendNotificationJob::dispatch($task, NotificationType::HeldStep, "Step held: {$title}", personalize: false, directMessagesOnly: true);
                }

                app(ThreadPush::class)->send(PushEvent::NeedsYou, $thread, app(PushRecipients::class)->forBlockedThread($thread), "Step held: {$title}", "thread-{$thread->id}-held-step", 'card-hold');
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    /**
     * Closes the thread's open holds without an answer: the session that waited for them is gone, so nothing is sent.
     * With `$endsUnsent` (a stop, `/clear`, a reset), an answer still on its way to Claude ends with them too, and its
     * message goes on as a plain message behind the gate.
     */
    public function endFor(Thread $thread, bool $endsUnsent = false): int
    {
        if (! $endsUnsent) {
            return $this->closeAll($thread, StepHoldAnswer::Ended, null, null);
        }

        $unsentQuery = StepHold::query()->where('thread_id', $thread->id)->whereIn('answer', StepHoldAnswer::REPLIED_TO_CLAUDE)->whereNull('reply_sent_at');
        // An answer that never reached Claude never allowed anything.
        ThreadAllowance::query()->whereIn('step_hold_id', $unsentQuery->clone()->select('id'))->delete();
        $this->unbindMessages(array_values(array_map(strval(...), $unsentQuery->clone()->whereNotNull('reply_message_uuid')->distinct()->pluck('reply_message_uuid')->all())));
        $unsent = $unsentQuery->update(['answer' => StepHoldAnswer::Ended->value, 'answered_by_user_id' => null, 'answered_at' => now(), 'reply_message_uuid' => null]);
        $closed = $this->closeAll($thread, StepHoldAnswer::Ended, null, null);

        if ($unsent > 0 && $closed === 0) {
            $this->emit($thread->id, false);
        }

        return $closed + $unsent;
    }

    /**
     * Tells the open pages that a hold of the thread changed, so they load the holds again.
     */
    public function changed(Thread $thread): void
    {
        $this->emit($thread->id, StepHold::isOpenIn($thread->id));
    }

    /**
     * A deny rule nobody can answer is Blocked, a step the safety check could not judge is a Safety check, and
     * everything else is a normal hold.
     */
    private static function kindFor(mixed $reasonType): StepHoldKind
    {
        return match ($reasonType) {
            'rule' => StepHoldKind::Blocked,
            'safetyCheck' => StepHoldKind::SafetyCheck,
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
