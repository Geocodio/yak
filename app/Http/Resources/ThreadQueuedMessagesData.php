<?php

namespace App\Http\Resources;

use App\Enums\SteeringMode;
use App\Models\PendingSteeringMessage;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\Decisions\ThreadDecisions;
use App\Services\Threads\ThreadAccess;

/**
 * Web only: the messages waiting for the thread's next turn, whatever channel they came from, with what
 * the viewer may do to each. Steered messages lead, as they reach Yak first; the requests follow in queue order, each with
 * its 1-based position and, once the thread has shared work, its author.
 *
 * @phpstan-type QueuedMessage array{id: int, text: string, mode: 'steer'|'queue', source: string, sourceLabel: ?string, authorName: ?string, sentAt: string, canSteer: bool, canSwitch: bool, canRemove: bool, canEditText: bool, canRaise: bool, attachments: list<array<string, mixed>>, author: ?PersonRef, position: ?int}
 * @phpstan-type PersonRef array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int}
 */
final class ThreadQueuedMessagesData
{
    /** @var array<string, string> */
    private const array SOURCE_LABELS = ['slack' => 'Slack', 'linear' => 'Linear', 'github_review' => 'GitHub'];

    /**
     * @return list<QueuedMessage>
     */
    public static function for(Thread $thread, User $viewer): array
    {
        if ($thread->is_legacy || ! $thread->tasks()->exists()) {
            return [];
        }

        $canDrive = app(ThreadAccess::class)->canDrive($viewer, $thread);

        $messages = PendingSteeringMessage::query()
            ->where('root_task_id', $thread->messagesRootTask()->id)
            ->notContinuedFrom($thread)
            // Two conditions in place of one with an "or": the "or" uses no index and reads every turn message for each row.
            ->whereNotExists(fn ($delivered) => $delivered->from('thread_turn_messages')->whereColumn('thread_turn_messages.pending_steering_message_id', 'pending_steering_messages.id'))
            ->whereNotExists(fn ($delivered) => $delivered->from('thread_turn_messages')->whereColumn('thread_turn_messages.uuid', 'pending_steering_messages.uuid'))
            ->with('attachments')
            ->orderBy('id')
            ->get()
            ->sortBy(fn (PendingSteeringMessage $message): array => [$message->mode === SteeringMode::Steer ? 0 : 1, $message->position ?? $message->id, $message->id], SORT_REGULAR)
            ->values();

        if ($messages->isEmpty()) {
            return [];
        }

        $person = PersonRefData::resolver($thread);
        $users = $thread->hasSharedWork() ? User::query()->whereKey($messages->pluck('author_user_id')->filter()->unique())->get()->keyBy('id') : collect();
        $rows = [];
        $position = 0;
        $heldId = ThreadDecisions::openFor($thread)?->pending_steering_message_id;

        foreach ($messages as $message) {
            $isRequest = $message->mode === SteeringMode::Queue && ! in_array($message->source, PendingSteeringMessage::YAK_SOURCES, true);
            $author = $thread->hasSharedWork() ? $person($users->get($message->author_user_id), $message->author_name, $message->author_user_id) : null;
            $rows[] = self::row($message, $canDrive && $message->id !== $heldId, $viewer, $author, $isRequest ? ++$position : null);
        }

        return $rows;
    }

    /**
     * `$canChange` is false for a viewer who cannot drive the thread and for the request an open decision holds.
     *
     * @param  PersonRef|null  $author
     * @return QueuedMessage
     */
    private static function row(PendingSteeringMessage $message, bool $canChange, User $viewer, ?array $author, ?int $position): array
    {
        // Yak's own text shows as one line and cannot be changed. A run of an automation can be dropped, a report from sub-threads not.
        $canRemove = $canChange && ! $message->isStackReport() && ! $message->takesAllowanceBack();
        $canChange = $canChange && ! $message->isWrittenInAPersonsName() && $message->held_job === null;

        return [
            'id' => $message->id,
            'text' => $message->shownText(),
            'mode' => $message->mode === SteeringMode::Steer ? 'steer' : 'queue',
            'source' => $message->source,
            'sourceLabel' => self::SOURCE_LABELS[$message->source] ?? null,
            'authorName' => $message->author_name,
            'sentAt' => $message->created_at?->toIso8601String() ?? '',
            'canSteer' => $message->canSteer(),
            'canSwitch' => $canChange && $message->decision === null,
            'canRemove' => $canRemove,
            'canEditText' => $canChange && $message->canEditTextBy($viewer),
            'canRaise' => $canChange && $message->canBeHeld(),
            'attachments' => array_values($message->attachments->map(fn (TaskAttachment $attachment): array => AttachmentData::from($attachment))->all()),
            'author' => $author,
            'position' => $position,
        ];
    }
}
