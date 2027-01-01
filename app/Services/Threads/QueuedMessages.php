<?php

namespace App\Services\Threads;

use App\Enums\SteeringMode;
use App\Exceptions\SandboxServerUnreachable;
use App\Exceptions\ThreadActionRefused;
use App\Models\AutomationRun;
use App\Models\PendingSteeringMessage;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\AutomationOutcomes;
use App\Services\Devices\ShortLockWait;
use App\Services\Teleport\ThreadOwnership;
use App\Services\Threads\Decisions\ThreadDecisions;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\Holds\StepHolds;
use App\Services\Threads\Notes\ThreadNotes;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Changes to messages waiting on a conversation: switch between queued and steered,
 * edit the text, or withdraw. A message that already reached the running turn is history
 * and refuses every change.
 */
class QueuedMessages
{
    public const DELIVERED_SENTENCE = 'Yak already has that message.';

    public const NOT_YOUR_MESSAGE_SENTENCE = 'Only the person who wrote this message can change its text.';

    public const STACK_REPORT_SENTENCE = 'Yak writes this report from the sub-threads, so it cannot be changed or removed.';

    public const AUTOMATION_SENTENCE = 'Yak writes this message for an automation, so it can only be removed.';

    public const REVIEW_SENTENCE = 'A GitHub review waits for the follow-up, so the reviewer is asked to look again.';

    public const NOTE_SET_SENTENCE = 'A note set waits for its turn and cannot be added to the current work.';

    public const HOLD_ANSWER_SENTENCE = 'This answers a held step. Remove it and answer again.';

    public const NARROWING_SENTENCE = 'This tells Claude what it may no longer do, so it cannot be changed or removed.';

    public const BUSY_SENTENCE = 'Yak is busy with this conversation. Try again in a few seconds.';

    public function __construct(private readonly SteeringDelivery $delivery) {}

    /**
     * `$message` is the row id (web) or its uuid (app).
     *
     * @throws ThreadActionRefused
     * @throws ValidationException
     */
    public function update(YakTask $rootTask, User $actingUser, int|string $message, ?SteeringMode $mode, ?string $text): PendingSteeringMessage
    {
        /** @var array{thread: Thread, kind: string, authorUserId: ?int, authorName: ?string, text: string}|null $action */
        $action = null;

        $pending = $this->shortTransaction(function () use ($rootTask, $actingUser, $message, $mode, $text, &$action): PendingSteeringMessage {
            $thread = $this->lockThread($rootTask);
            $pending = $this->findLocked($rootTask, $message);

            // The team decided on the text a decision card showed, so a held request or one that carries a card stays as it is.
            if ($pending->decision !== null || ($thread !== null && app(ThreadDecisions::class)->holds($pending, $thread))) {
                throw new ThreadActionRefused('decision_waits', ThreadDecisions::DECISION_WAITS_SENTENCE, [], 409);
            }

            // An answer to held steps is what the person approved: it is withdrawn and answered again, never edited.
            if ($pending->isHoldAnswer() && (($text !== null && $text !== $pending->text) || ($mode !== null && $mode !== $pending->mode))) {
                throw new ThreadActionRefused('hold_answer', self::HOLD_ANSWER_SENTENCE, [], 409);
            }

            if ($pending->takesAllowanceBack() && $text !== null && $text !== $pending->text) {
                throw new ThreadActionRefused('allowance_removed', self::NARROWING_SENTENCE, [], 409);
            }

            if ($pending->isWrittenInAPersonsName() && (($text !== null && $text !== $pending->text) || $mode === SteeringMode::Steer)) {
                throw new ThreadActionRefused('stack_report', $pending->isStackReport() ? self::STACK_REPORT_SENTENCE : self::AUTOMATION_SENTENCE, [], 409);
            }

            if ($text !== null && $text !== $pending->text && ! $pending->canEditTextBy($actingUser)) {
                throw new ThreadActionRefused(ThreadActionRefused::NOT_YOUR_MESSAGE, self::NOT_YOUR_MESSAGE_SENTENCE, [], 403);
            }

            if ($mode === SteeringMode::Steer && ! $pending->canSteer()) {
                throw ValidationException::withMessages(['mode' => $pending->note_set === null ? self::REVIEW_SENTENCE : self::NOTE_SET_SENTENCE]);
            }

            $changesMode = $mode !== null && $mode !== $pending->mode;

            $pending->update(array_filter(['mode' => $mode, 'text' => $text], fn (mixed $value): bool => $value !== null));

            if ($changesMode && $thread !== null) {
                $action = ['thread' => $thread, 'kind' => $mode === SteeringMode::Steer ? 'queue.steered' : 'queue.queued', 'authorUserId' => $pending->author_user_id, 'authorName' => $pending->author_name, 'text' => $pending->text];
            }

            if ($mode === SteeringMode::Steer && $thread !== null && app(ThreadOwnership::class)->yakMayRunTurns($thread)) {
                if ($pending->uuid === null) {
                    $pending->forceFill(['uuid' => (string) Str::uuid()])->save();
                }

                // A steer no turn can take waits as the sender's own request, and nothing is announced.
                try {
                    $isDelivered = $this->delivery->deliver($thread, $pending);
                } catch (SandboxServerUnreachable) {
                    throw new ThreadActionRefused(SandboxServerUnreachable::CODE, SandboxServerUnreachable::SENTENCE, [], 503);
                }

                if (! $isDelivered) {
                    $pending->forceFill(['mode' => SteeringMode::Queue])->save();
                    $action = null;
                }
            }

            return $pending;
        });

        if ($action !== null) {
            $this->announce($action, $actingUser);
        }

        return $pending;
    }

    /**
     * @throws ThreadActionRefused
     */
    public function withdraw(YakTask $rootTask, int|string $message, ?User $actingUser = null): void
    {
        /** @var array{thread: Thread, kind: string, authorUserId: ?int, authorName: ?string, text: string}|null $action */
        $action = null;

        $this->shortTransaction(function () use ($rootTask, $message, $actingUser, &$action): void {
            $thread = $this->lockThread($rootTask);
            $pending = $this->findLocked($rootTask, $message);

            if ($pending->isStackReport()) {
                throw new ThreadActionRefused('stack_report', self::STACK_REPORT_SENTENCE, [], 409);
            }

            // The list already shows the allowance as gone, and only this message tells Claude.
            if ($pending->takesAllowanceBack()) {
                throw new ThreadActionRefused('allowance_removed', self::NARROWING_SENTENCE, [], 409);
            }

            if ($thread !== null && app(ThreadDecisions::class)->holds($pending, $thread)) {
                throw new ThreadActionRefused('decision_waits', ThreadDecisions::DECISION_WAITS_SENTENCE, [], 409);
            }

            // Withdrawing an answer to held steps opens them again; only its author or a person who may answer does it.
            if ($pending->isHoldAnswer() && $thread !== null) {
                if ($actingUser === null || ($actingUser->id !== $pending->author_user_id && ! HoldAnswerers::canAnswer($thread, $actingUser))) {
                    throw new ThreadActionRefused(ThreadActionRefused::NOT_YOUR_MESSAGE, self::NOT_YOUR_MESSAGE_SENTENCE, [], 403);
                }

                app(StepHolds::class)->reopenBoundTo($thread->id, (string) $pending->uuid);
            }

            $action = $thread === null ? null : ['thread' => $thread, 'kind' => 'queue.removed', 'authorUserId' => $pending->author_user_id, 'authorName' => $pending->author_name, 'text' => $pending->shownText()];
            $pending->withdraw();
            $pending->releaseHeldTask();
            $run = AutomationRun::ofSendKey($pending->send_key);

            if ($run !== null) {
                app(AutomationOutcomes::class)->removed($run, $actingUser);
            }

            if ($pending->note_set !== null) {
                app(ThreadNotes::class)->returnToReady($pending);
            }

            if ($thread !== null) {
                app(ThreadQueue::class)->clearWhenNothingWaits($thread);
            }
        });

        if ($action !== null && $actingUser !== null) {
            $this->announce($action, $actingUser);
        }
    }

    /**
     * Tells the thread who changed another person's waiting message. A person changing their own
     * message is not an action on someone else's request, so nothing is recorded. Runs after the
     * transaction commits and never fails the change.
     *
     * @param  array{thread: Thread, kind: string, authorUserId: ?int, authorName: ?string, text: string}  $action
     */
    private function announce(array $action, User $actor): void
    {
        ['thread' => $thread, 'kind' => $kind, 'authorUserId' => $authorUserId, 'authorName' => $authorName, 'text' => $text] = $action;

        if ($authorUserId === $actor->id) {
            return;
        }

        try {
            app(ThreadActions::class)->record($thread, $kind, $actor, ['forUser' => $authorUserId === null ? null : User::query()->find($authorUserId), 'forName' => $authorName, 'text' => $text]);
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    /**
     * @template TReturn
     *
     * @param  \Closure(): TReturn  $callback
     * @return TReturn
     */
    private function shortTransaction(\Closure $callback): mixed
    {
        return ShortLockWait::transaction(
            $callback,
            fn (): ThreadActionRefused => new ThreadActionRefused('unavailable', self::BUSY_SENTENCE, [], 503),
        );
    }

    private function lockThread(YakTask $rootTask): ?Thread
    {
        return $rootTask->thread_id === null ? null : Thread::query()->lockForUpdate()->find($rootTask->thread_id);
    }

    /**
     * The message, locked against the runner handing it to Yak.
     *
     * @throws ThreadActionRefused when it is gone or was already handed to a turn
     */
    private function findLocked(YakTask $rootTask, int|string $message): PendingSteeringMessage
    {
        $pending = PendingSteeringMessage::where('root_task_id', $rootTask->id)
            ->where(is_int($message) ? 'id' : 'uuid', $message)
            ->lockForUpdate()
            ->with('attachments')
            ->first();

        $isDelivered = $pending !== null && ThreadTurnMessage::query()
            ->where(fn ($query) => $query->where('pending_steering_message_id', $pending->id)->orWhere('uuid', $pending->uuid))
            ->exists();

        if ($pending === null || $isDelivered) {
            throw ThreadActionRefused::because(ThreadActionRefused::MESSAGE_DELIVERED, self::DELIVERED_SENTENCE);
        }

        return $pending;
    }
}
