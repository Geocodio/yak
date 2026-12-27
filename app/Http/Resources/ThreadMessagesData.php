<?php

namespace App\Http\Resources;

use App\Enums\StepHoldAnswer;
use App\Enums\TaskRunKind;
use App\Enums\ThreadSource;
use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Models\PendingSteeringMessage;
use App\Models\StepHold;
use App\Models\TaskAttachment;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadNote;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Stacks\StackText;
use App\Services\Threads\Holds\StepHolds;
use App\Services\Threads\LegacyConversation;
use App\Services\Threads\Notes\NoteSetText;
use App\Services\Threads\RunnerRecovery;
use App\Services\Threads\SandboxMemory;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadComments;
use App\Services\Threads\ThreadOrigin;
use App\Services\Walkthroughs\WalkthroughTurn;
use App\Support\AttachmentReferences;
use App\Support\ChannelCard;
use App\Support\EmailBody;
use App\Support\Markdown;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The person's messages in a thread, in send order, with whether the model has
 * taken each one in. State follows `thread_turn_messages`.
 *
 * @phpstan-type ReviewRow array{reviewer: ?string, avatarUrl: ?string, state: string, summaryHtml: string, url: ?string, comments: list<array{id: ?int, author: ?string, bodyHtml: string, file: ?string, line: ?int, diff: list<string>, url: ?string}>}
 *
 * @phpstan-import-type Card from ChannelCard
 *
 * @phpstan-type AnsweredQuestions array{questions: list<array{header: string, question: string, options: list<array{label: string, description: string|null, chosen: bool}>, other: string|null, skipped: bool}>, note: string|null, leftToClaude: bool, cancelled: bool}
 * @phpstan-type NoteSetCard array{notes: list<array{id: int, number: int, surface: 'code'|'shared_file'|'app'|'api_response', path: string, side: 'old'|'new'|'file', startLine: int, endLine: int, artifactId?: string, version?: int, where: string, quote: string, body: string, author: ?array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int}}>}
 * @phpstan-type MessageRow array{sandboxMemory?: ?array{kind: 'restarted'|'raised'|'warned', title: string, body: string, processes: list<array{command: string, count: int, memory: string}>, footer: string}, decision?: ?array{id: int, role: 'request'|'both'|'pick'|'mix'|'withdrawn'}, noteSet?: ?NoteSetCard, answeredQuestions?: ?AnsweredQuestions, review?: ?ReviewRow, channelCard?: ?Card, id: string, uuid: ?string, text: string, authorName: ?string, authorInitials: string, via: ?array{key: string, label: string, reference: ?string, url: ?string}, isReply: bool, isRetry: bool, retryNumber: ?int, model: ?string, effort: ?string, state: 'pending'|'read'|'cancelled', canEditText: bool, intent: ?string, sendKey: ?string, mode: 'steer'|'queue'|null, sentAt: string, readAfterSequence: ?int, attachmentIds: list<int>, bodyHtml: string, attachments: list<array<string, mixed>>, author?: ?array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int}, startedFrom?: array{threadId: ?string, title: ?string}, email?: array{noteHtml: string, forwarded: ?array{from: ?string, date: ?string, subject: ?string, bodyHtml: string}}}
 */
final class ThreadMessagesData
{
    /** How many diff lines a review comment shows above it, as GitHub does. */
    private const int DIFF_CONTEXT_LINES = 4;

    /**
     * @return list<MessageRow>
     */
    public static function for(Thread $thread, ?User $viewer = null): array
    {
        if ($thread->is_legacy) {
            return LegacyConversation::for($thread)['messages'];
        }

        $rows = ThreadTurnMessage::query()
            ->whereHas('taskRun', fn ($runs) => $runs->where('thread_id', $thread->id))
            ->with(['taskRun.task.attachments', 'taskRun.task.author', 'taskRun.task.startedBy', 'taskRun.driver', 'pendingSteeringMessage.attachments', 'attachments', 'author'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        // Files sent before messages carried their own belong to the task's first run.
        $firstRunIds = TaskRun::query()
            ->whereIn('yak_task_id', $rows->pluck('taskRun.yak_task_id')->filter()->unique())
            ->groupBy('yak_task_id')
            ->selectRaw('min(id) as id')
            ->pluck('id');

        $readAt = self::readSequences($thread);
        $person = PersonRefData::resolver($thread);
        $messages = [];

        foreach ($rows as $row) {
            $run = $row->taskRun;

            if ($run === null) {
                continue;
            }

            $steer = $row->kind === TurnMessageKind::Steer ? $row->pendingSteeringMessage : null;

            // A steer keeps its own text, so it still shows once its pending row is drained.
            if ($row->kind === TurnMessageKind::Steer && $steer === null && blank($row->text)) {
                continue;
            }

            // A message Yak re-sends to a restarted runner is no request, and the recording card shows that the filming is skipped.
            if (in_array($row->intent, [RunnerRecovery::INTENT, WalkthroughTurn::SKIP_INTENT], true)) {
                continue;
            }

            // A turn started from queued messages alone carries its prompt row only to track the turn.
            if ($row->kind === TurnMessageKind::Prompt && $row->text === '' && $row->intent === null) {
                continue;
            }

            // A turn that no person started shows no message; only the first turn of a task shows the task's own request.
            if ($row->kind === TurnMessageKind::Prompt && $row->text === null && $row->intent === null && $run->kind !== TaskRunKind::Retry && ! $firstRunIds->contains($run->id)) {
                continue;
            }

            // A hand-over between threads of a stack shows as `stack.message` lines. Hand-over rows written before those events existed have no line, so they stay in the conversation.
            if ($row->kind === TurnMessageKind::Steer && self::isStackHandOver($row)) {
                continue;
            }

            $channelSource = $steer->source ?? $row->source;
            $authorName = $row->author_name ?? $steer?->author_name;
            $isChannelSteer = $row->kind === TurnMessageKind::Steer && ($steer !== null || $row->author_name !== null || $row->source !== null);

            // A message shows the files it carried; the task's unlinked request files belong to its first run.
            $files = $steer !== null
                ? $steer->attachments
                : $row->attachments->concat($firstRunIds->contains($run->id)
                    ? ($run->task?->attachments->where('context', TaskAttachment::CONTEXT_REQUEST)->whereNull('thread_turn_message_id') ?? [])
                    : [])->unique('id')->values();
            $attachments = array_values($files->map(fn (TaskAttachment $attachment): array => AttachmentData::from($attachment))->all());
            // Only the prompt that starts a retry is the retry row; anything a person sends during it is their own message. A task whose first attempt failed before its turn started has a retry as its first run, so that run shows the request.
            $isRetry = $row->kind === TurnMessageKind::Prompt && $run->kind === TaskRunKind::Retry && ! $firstRunIds->contains($run->id);

            if ($isRetry) {
                $files = collect();
                $attachments = [];
            }

            $text = $isRetry ? '' : ($steer !== null ? $steer->text : ($row->text ?? (string) $run->task?->description));
            $references = array_values(array_filter(array_column($attachments, 'reference')));
            // Only the stored source says that an automation wrote it. A prompt row with text of its own is a person who pressed "Keep going".
            $isAutomationRun = $channelSource === PendingSteeringMessage::AUTOMATION_SOURCE && ($row->kind !== TurnMessageKind::Prompt || $row->text === null);

            if ($isAutomationRun) {
                $text = StackText::line($text);
            }

            $author = $isAutomationRun ? self::author($run->task) : ($isChannelSteer
                ? self::channelReply($channelSource) + self::author(null, $authorName)
                : (($run->task !== null && $firstRunIds->contains($run->id))
                    ? self::author($run->task, $run->task->author?->name, $run->task->author_name, $run->driver?->name, $run->task->startedBy?->name)
                    : self::author(null, $run->driver?->name)));

            $reviewFeedback = $isRetry ? null : ($steer !== null ? $steer->review_feedback : ($row->review_feedback ?? ($firstRunIds->contains($run->id) ? $run->task?->review_feedback : null)));

            // A review links its source to the review on the pull request.
            if ($reviewFeedback !== null) {
                $author['via'] = [
                    'key' => ThreadSource::Github->value,
                    'label' => ThreadSource::Github->label(),
                    'reference' => $run->task?->pr_number !== null ? '#' . $run->task->pr_number : null,
                    'url' => is_string($reviewFeedback['url'] ?? null) ? $reviewFeedback['url'] : null,
                ];
                $author['isReply'] = true;
            }

            $channelCard = $isRetry ? null : ($steer !== null ? $steer->channel_card : ($row->channel_card ?? ($firstRunIds->contains($run->id) ? $run->task?->channel_card : null)));

            // A reply links its source to the message it came from.
            if ($channelCard !== null && $author['isReply'] && $author['via'] !== null && $author['via']['url'] === null) {
                $author['via']['url'] = is_string($channelCard['url'] ?? null) ? $channelCard['url'] : null;
            }

            $answeredQuestions = $isRetry ? null : ($steer !== null ? $steer->answered_questions : $row->answered_questions);
            $noteSet = $isRetry ? null : ($row->note_set ?? $steer?->note_set);

            $email = ! $isRetry && $steer === null && $row->kind === TurnMessageKind::Prompt && $run->task?->source === 'email' && $firstRunIds->contains($run->id)
                ? self::emailBlocks($text, $references)
                : null;

            // A steer row is made when Yak hands the message over; the person sent it when its pending row was made.
            $sentAt = $steer !== null ? $steer->created_at : self::sentAtOfPrompt($row, $run, $firstRunIds);

            $message = [
                'id' => 'turn-message-' . $row->id,
                'channelCard' => $channelCard === null ? null : self::channelCard($channelCard),
                'review' => $reviewFeedback === null ? null : self::review($reviewFeedback),
                'answeredQuestions' => $answeredQuestions === null ? null : self::answeredQuestions($answeredQuestions),
                'noteSet' => self::noteSet($noteSet),
                'decision' => $isRetry ? null : self::decision($row->decision ?? $steer?->decision),
                'uuid' => $row->uuid,
                // The assembled prompt on task_runs is never shown; it carries Yak's own notes.
                'text' => $text,
                ...$author,
                'author' => $isAutomationRun ? null : $person($row->author, $authorName ?? $author['authorName'], $row->author_user_id),
                'isRetry' => $isRetry,
                'retryNumber' => $isRetry ? TaskRun::query()->where('yak_task_id', $run->yak_task_id)->where('kind', TaskRunKind::Retry)->where('id', '<=', $run->id)->whereNotIn('id', $firstRunIds)->count() : null,
                'model' => $steer !== null ? $steer->model : $run->model,
                'effort' => $steer !== null ? $steer->effort : $run->effort,
                'state' => match ($row->state) {
                    TurnMessageState::Sent, TurnMessageState::Queued => 'pending',
                    TurnMessageState::Started, TurnMessageState::Completed => 'read',
                    TurnMessageState::Cancelled => 'cancelled',
                },
                'canEditText' => false,
                'intent' => self::shownIntent($row),
                'sendKey' => $row->send_key,
                'mode' => null,
                'sentAt' => $sentAt?->toIso8601String() ?? '',
                'readAfterSequence' => $readAt['messages'][$row->uuid] ?? ($row->state === TurnMessageState::Cancelled ? self::sequenceAt($thread, $sentAt) : null) ?? self::sequenceWhenSteered($thread, $row, $readAt['turns'][$run->id] ?? null) ?? $readAt['turns'][$run->id] ?? self::sequenceWhenSent($thread, $row, $run),
                'bodyHtml' => self::markMentions(AttachmentReferences::linkInHtml(Markdown::toHtml($text), $references), $channelCard),
                'attachments' => $attachments,
                'attachmentIds' => array_values($files->pluck('id')->map(fn ($id): int => (int) $id)->all()),
            ];

            if ($email !== null) {
                $message['email'] = $email;
            }

            if (! $isRetry && $row->kind === TurnMessageKind::Prompt && $firstRunIds->contains($run->id) && $run->task?->startedFromThreadId() !== null) {
                $message['startedFrom'] = self::startedFrom($run->task->startedFromThreadId(), $viewer);
            }

            $messages[] = $message;
        }

        $messages = self::withSandboxMemory($thread, $messages, $person);

        $root = $thread->tasks()->oldest()->first()?->rootTask();

        // The first turn writes its message row later, so until a run exists the starting request is the pending message.
        if ($rows->isEmpty() && $root !== null && filled($root->description) && ! $thread->runs()->exists()) {
            $continuesLegacy = $thread->continued_from_thread_id !== null && Thread::query()->withoutGlobalScopes()->whereKey($thread->continued_from_thread_id)->where('is_legacy', true)->exists();
            $request = $continuesLegacy ? ($thread->headTask() ?? $root) : $root;
            $startedFromId = $request->startedFromThreadId();
            $message = self::initialMessage($request, $person);

            if ($startedFromId !== null) {
                $message['startedFrom'] = self::startedFrom($startedFromId, $viewer);
            }

            $messages[] = $message;
        }

        $delivered = array_filter(array_column($messages, 'uuid'));
        $undelivered = $root === null ? collect() : PendingSteeringMessage::query()
            ->where('root_task_id', $root->id)
            ->whereIn('source', ['thread', PendingSteeringMessage::AGENT_SOURCE])
            ->with('attachments')
            ->orderBy('id')
            ->get()
            ->reject(fn (PendingSteeringMessage $queued): bool => in_array($queued->uuid, $delivered, true));

        // A message typed while the thread waits is saved but not handed to a turn yet.
        foreach ($undelivered as $queued) {
            $attachments = array_values($queued->attachments->map(fn (TaskAttachment $attachment): array => AttachmentData::from($attachment))->all());

            $messages[] = [
                'id' => 'queued-message-' . $queued->id,
                'answeredQuestions' => $queued->answered_questions === null ? null : self::answeredQuestions($queued->answered_questions),
                'noteSet' => self::noteSet($queued->note_set),
                'decision' => self::decision($queued->decision),
                'uuid' => $queued->uuid,
                'text' => $queued->text,
                ...self::author(null, $queued->author_name),
                'author' => $person(null, $queued->author_name),
                'isRetry' => false,
                'retryNumber' => null,
                'model' => $queued->model,
                'effort' => $queued->effort,
                'state' => 'pending',
                'canEditText' => $queued->canEditTextBy($viewer),
                'intent' => null,
                'sendKey' => $queued->send_key,
                'mode' => $queued->mode->value,
                'sentAt' => $queued->created_at?->toIso8601String() ?? '',
                'readAfterSequence' => null,
                'bodyHtml' => AttachmentReferences::linkInHtml(Markdown::toHtml($queued->text), array_values(array_filter(array_column($attachments, 'reference')))),
                'attachments' => $attachments,
                'attachmentIds' => array_values($queued->attachments->pluck('id')->map(fn ($id): int => (int) $id)->all()),
            ];
        }

        return self::withNoteAuthors($thread, $messages);
    }

    /**
     * Puts the sandbox memory notices of the thread's runs into the conversation where they happened.
     *
     * @param  list<MessageRow>  $messages
     * @return list<MessageRow>
     */
    private static function withSandboxMemory(Thread $thread, array $messages, Closure $person): array
    {
        $notices = [];

        foreach (TaskRun::query()->where('thread_id', $thread->id)->whereNotNull('oom_events')->orderBy('id')->get(['id', 'oom_events']) as $run) {
            foreach ($run->oom_events ?? [] as $index => $event) {
                if ($event['action'] !== 'stopped') {
                    $notices[] = self::sandboxMemoryRow("sandbox-memory-{$run->id}-{$index}", $event, $person);
                }
            }
        }

        if ($notices === []) {
            return $messages;
        }

        foreach ($notices as $notice) {
            $position = count($messages);

            foreach ($messages as $index => $message) {
                if ($message['sentAt'] > $notice['sentAt']) {
                    $position = $index;

                    break;
                }
            }

            array_splice($messages, $position, 0, [$notice]);
        }

        return $messages;
    }

    /**
     * @param  array{at: string, limitBytes: int, usedBytes: ?int, action: string, raisedLimit: ?string, top: list<array{command: string, count: int, rssBytes: int}>}  $event
     * @return MessageRow
     */
    private static function sandboxMemoryRow(string $id, array $event, Closure $person): array
    {
        $limit = SandboxMemory::gigabytes($event['limitBytes']);
        $raised = $event['raisedLimit'] === null ? null : SandboxMemory::gigabytes(SandboxMemory::bytes($event['raisedLimit']));
        $used = $event['usedBytes'] === null ? null : number_format($event['usedBytes'] / 1024 ** 3, 1);

        [$title, $body, $footer] = match ($event['action']) {
            'warned' => [
                'The sandbox is close to its memory limit',
                $used === null ? "The sandbox is close to its {$limit} limit." : "It is using {$used} of {$limit}.",
                'Yak was asked to stop processes it no longer needs.',
            ],
            'raised' => [
                "The sandbox ran out of memory again, so Yak gave it {$raised}",
                "It reached its {$limit} limit a second time and Claude Code was stopped. Yak restarted the sandbox with {$raised}.",
                'Yak picks up where it left off.',
            ],
            default => [
                'The sandbox ran out of memory, so Yak restarted it',
                "It reached its {$limit} limit and Claude Code was stopped. Yak restarted the sandbox, which ended the processes left running.",
                'Yak picks up where it left off.',
            ],
        };

        return [
            'id' => $id,
            'noteSet' => null,
            'decision' => null,
            'channelCard' => null,
            'sandboxMemory' => [
                'kind' => $event['action'] === 'warned' ? 'warned' : ($event['action'] === 'raised' ? 'raised' : 'restarted'),
                'title' => $title,
                'body' => $body,
                'processes' => array_map(fn (array $process): array => ['command' => $process['command'], 'count' => $process['count'], 'memory' => SandboxMemory::gigabytes($process['rssBytes'])], $event['top']),
                'footer' => $footer,
            ],
            'uuid' => null,
            'text' => $title,
            ...self::author(null, 'Yak'),
            'author' => $person(null, 'Yak'),
            'isRetry' => false,
            'retryNumber' => null,
            'model' => null,
            'effort' => null,
            'state' => 'read',
            'canEditText' => false,
            'intent' => null,
            'sendKey' => null,
            'mode' => null,
            'sentAt' => CarbonImmutable::parse($event['at'])->toIso8601String(),
            'readAfterSequence' => null,
            'bodyHtml' => '',
            'attachments' => [],
            'attachmentIds' => [],
        ];
    }

    private static function isStackHandOver(ThreadTurnMessage $row): bool
    {
        return $row->source === PendingSteeringMessage::STACK_SOURCE;
    }

    /**
     * The first message of a task shows the time its person sent it, not the time the turn started after a wait.
     *
     * @param  Collection<int|string, mixed>  $firstRunIds
     */
    private static function sentAtOfPrompt(ThreadTurnMessage $row, TaskRun $run, Collection $firstRunIds): ?CarbonInterface
    {
        $taskSentAt = $run->task?->created_at;

        if ($row->kind === TurnMessageKind::Prompt && $firstRunIds->contains($run->id) && $taskSentAt !== null && $row->created_at !== null && $taskSentAt->lt($row->created_at)) {
            return $taskSentAt;
        }

        return $row->created_at;
    }

    /**
     * @return array{id: string, noteSet: null, decision: null, channelCard: ?Card, uuid: ?string, text: string, authorName: ?string, authorInitials: string, via: ?array{key: string, label: string, reference: ?string, url: ?string}, isReply: bool, isRetry: bool, retryNumber: ?int, model: ?string, effort: ?string, state: 'pending'|'read'|'cancelled', canEditText: bool, intent: ?string, sendKey: ?string, mode: 'steer'|'queue'|null, sentAt: string, readAfterSequence: ?int, attachmentIds: list<int>, bodyHtml: string, attachments: list<array<string, mixed>>, author: ?array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int}, email?: array{noteHtml: string, forwarded: ?array{from: ?string, date: ?string, subject: ?string, bodyHtml: string}}}
     */
    private static function initialMessage(YakTask $task, Closure $person): array
    {
        $files = $task->attachments()->where('context', TaskAttachment::CONTEXT_REQUEST)->whereNull('thread_turn_message_id')->get();
        $attachments = array_values($files->map(fn (TaskAttachment $attachment): array => AttachmentData::from($attachment))->all());

        $references = array_values(array_filter(array_column($attachments, 'reference')));
        $isAutomationRun = $task->source === PendingSteeringMessage::AUTOMATION_SOURCE;
        $text = $isAutomationRun ? StackText::line((string) $task->description) : (string) $task->description;
        $email = $task->source === 'email' ? self::emailBlocks((string) $task->description, $references) : null;

        $message = [
            'id' => 'initial-message',
            'noteSet' => null,
            'decision' => null,
            'channelCard' => $task->channel_card === null ? null : self::channelCard($task->channel_card),
            'uuid' => null,
            'text' => $text,
            ...($author = $isAutomationRun ? self::author($task) : self::author($task, $task->author?->name, $task->author_name, $task->startedBy?->name)),
            'author' => $isAutomationRun ? null : $person($task->author, $author['authorName'], $task->author_user_id),
            'isRetry' => false,
            'retryNumber' => null,
            'model' => null,
            'effort' => null,
            'state' => 'pending',
            'canEditText' => false,
            'intent' => null,
            'sendKey' => null,
            'mode' => null,
            'sentAt' => $task->created_at?->toIso8601String() ?? '',
            'readAfterSequence' => null,
            'bodyHtml' => $email === null
                ? AttachmentReferences::linkInHtml(Markdown::toHtml($text), $references)
                : $email['noteHtml'] . ($email['forwarded'] === null ? '' : "\n<hr>\n" . $email['forwarded']['bodyHtml']),
            'attachments' => $attachments,
            'attachmentIds' => array_values($files->pluck('id')->map(fn ($id): int => (int) $id)->all()),
        ];

        return $email === null ? $message : [...$message, 'email' => $email];
    }

    /**
     * The request of an email read as an email: the person's note, then the forwarded mail with its own header.
     *
     * @param  list<string>  $references
     * @return array{noteHtml: string, forwarded: ?array{from: ?string, date: ?string, subject: ?string, bodyHtml: string}}
     */
    private static function emailBlocks(string $description, array $references): array
    {
        $parts = EmailBody::split($description);
        $forwarded = $parts['forwarded'];

        return [
            'noteHtml' => EmailBody::html($parts['note'], $references),
            'forwarded' => $forwarded === null ? null : [
                'from' => $forwarded['from'],
                'date' => $forwarded['date'],
                'subject' => $forwarded['subject'],
                'bodyHtml' => EmailBody::html($forwarded['body'], $references),
            ],
        ];
    }

    /**
     * The decision a request waited on, as the conversation names it: which decision and what the message is in it.
     *
     * @param  array<string, mixed>|null  $card
     * @return array{id: int, role: 'request'|'both'|'pick'|'mix'|'withdrawn'}|null
     */
    private static function decision(?array $card): ?array
    {
        return $card === null ? null : ['id' => $card['id'], 'role' => $card['role']];
    }

    /**
     * The answer to a step held in a recording carries the recording on; the page shows what the person did.
     */
    private static function shownIntent(ThreadTurnMessage $row): ?string
    {
        if ($row->intent !== WalkthroughTurn::INTENT) {
            return $row->intent;
        }

        $answer = StepHold::query()->where('reply_message_uuid', $row->uuid)->first()?->answer;

        return match ($answer) {
            null => $row->intent,
            StepHoldAnswer::Replied => null,
            default => StepHolds::ANSWER_INTENT,
        };
    }

    /**
     * A stored note set as the conversation shows it: where each note points in words, never the stored lines. The
     * author of a note is named later, once for the whole page, by {@see withNoteAuthors()}.
     *
     * @param  array{notes: list<array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'code', repo: string, path: string, side: 'old'|'new'|'file', startLine: int, endLine: int, quote: string, body: string}|array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'shared_file', artifactId: string, fileName: string, version: int, selector: string, tag: string, quote: string, body: string, elementPath?: ?string, claudeYakId?: ?string}|array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'app', path: string, selector: string, tag: string, quote: string, body: string, elementPath: ?string}|array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'api_response', responseId: string, requestName: string, method: string, path: string, status: ?int, body: string}>}|null  $card
     * @return NoteSetCard|null
     */
    private static function noteSet(?array $card): ?array
    {
        if ($card === null) {
            return null;
        }

        $notes = [];

        foreach ($card['notes'] as $note) {
            $notes[] = match ($note['surface']) {
                'code' => [
                    'id' => $note['id'],
                    'number' => $note['number'],
                    'surface' => 'code',
                    'path' => $note['path'],
                    'side' => $note['side'],
                    'startLine' => $note['startLine'],
                    'endLine' => $note['endLine'],
                    'where' => NoteSetText::where($note),
                    'quote' => $note['quote'],
                    'body' => $note['body'],
                    'author' => null,
                ],
                'shared_file' => [
                    'id' => $note['id'],
                    'number' => $note['number'],
                    'surface' => 'shared_file',
                    'path' => $note['fileName'],
                    'side' => 'file',
                    'startLine' => 0,
                    'endLine' => 0,
                    'artifactId' => $note['artifactId'],
                    'version' => $note['version'],
                    'where' => NoteSetText::where($note),
                    'quote' => $note['quote'],
                    'body' => $note['body'],
                    'author' => null,
                ],
                'api_response' => [
                    'id' => $note['id'],
                    'number' => $note['number'],
                    'surface' => 'api_response',
                    'path' => $note['path'],
                    'side' => 'file',
                    'startLine' => 0,
                    'endLine' => 0,
                    'where' => NoteSetText::where($note),
                    'quote' => '',
                    'body' => $note['body'],
                    'author' => null,
                ],
                'app' => [
                    'id' => $note['id'],
                    'number' => $note['number'],
                    'surface' => 'app',
                    'path' => $note['path'],
                    'side' => 'file',
                    'startLine' => 0,
                    'endLine' => 0,
                    'where' => NoteSetText::where($note),
                    'quote' => $note['quote'],
                    'body' => $note['body'],
                    'author' => null,
                ],
            };
        }

        return ['notes' => $notes];
    }

    /**
     * Names the people behind the notes of every note set, in one query for the whole page. Alone, a note has no
     * author and nothing is read.
     *
     * @param  list<MessageRow>  $messages
     * @return list<MessageRow>
     */
    private static function withNoteAuthors(Thread $thread, array $messages): array
    {
        if (! $thread->hasSharedWork()) {
            return $messages;
        }

        $stored = [];

        foreach ($messages as $message) {
            foreach (($message['noteSet']['notes'] ?? []) as $note) {
                $stored[$note['id']] = true;
            }
        }

        if ($stored === []) {
            return $messages;
        }

        $authors = ThreadNote::query()->whereKey(array_keys($stored))->get(['id', 'author_user_id', 'author_name'])->keyBy('id');
        $users = User::query()->whereKey($authors->pluck('author_user_id')->filter()->unique()->all())->get()->keyBy('id');
        $person = PersonRefData::resolver($thread);

        return array_map(function (array $message) use ($authors, $users, $person): array {
            if (($message['noteSet'] ?? null) === null) {
                return $message;
            }

            $message['noteSet']['notes'] = array_map(function (array $note) use ($authors, $users, $person): array {
                $author = $authors->get($note['id']);

                return [...$note, 'author' => $author === null ? null : $person($users->get($author->author_user_id), $author->author_name, $author->author_user_id)];
            }, $message['noteSet']['notes']);

            return $message;
        }, $messages);
    }

    /**
     * A GitHub review shaped the way the thread shows it: Markdown rendered, and each diff cut to the lines
     * the comment sits on, as GitHub shows them.
     *
     * @param  array<string, mixed>  $feedback
     * @return ReviewRow
     */
    private static function review(array $feedback): array
    {
        $reviewer = is_string($feedback['reviewer'] ?? null) ? $feedback['reviewer'] : null;

        return [
            'reviewer' => $reviewer,
            'avatarUrl' => $reviewer === null ? null : 'https://github.com/' . rawurlencode($reviewer) . '.png?size=48',
            'state' => (string) ($feedback['state'] ?? ''),
            'summaryHtml' => Markdown::toHtml((string) ($feedback['summary'] ?? '')),
            'url' => is_string($feedback['url'] ?? null) ? $feedback['url'] : null,
            'comments' => array_values(array_map(fn (array $comment): array => [
                'id' => is_int($comment['id'] ?? null) ? $comment['id'] : null,
                'author' => is_string($comment['author'] ?? null) ? $comment['author'] : null,
                'bodyHtml' => Markdown::toHtml((string) ($comment['body'] ?? '')),
                'file' => is_string($comment['file'] ?? null) ? $comment['file'] : null,
                'line' => is_int($comment['line'] ?? null) ? $comment['line'] : null,
                'diff' => array_slice(array_values(array_filter(
                    explode("\n", (string) ($comment['diff_hunk'] ?? '')),
                    fn (string $line): bool => $line !== '' && ! str_starts_with($line, '@@'),
                )), -self::DIFF_CONTEXT_LINES),
                'url' => is_string($comment['url'] ?? null) ? $comment['url'] : null,
            ], array_filter((array) ($feedback['comments'] ?? []), 'is_array'))),
        ];
    }

    /**
     * Stored answers to Claude's questions in the shape the thread reads, with every field checked.
     *
     * @param  array<string, mixed>  $stored
     * @return AnsweredQuestions
     */
    private static function answeredQuestions(array $stored): array
    {
        return [
            'questions' => array_values(array_map(fn (array $question): array => [
                'header' => (string) ($question['header'] ?? ''),
                'question' => (string) ($question['question'] ?? ''),
                'options' => array_values(array_map(fn (array $option): array => [
                    'label' => (string) ($option['label'] ?? ''),
                    'description' => is_string($option['description'] ?? null) ? $option['description'] : null,
                    'chosen' => ($option['chosen'] ?? false) === true,
                ], array_filter((array) ($question['options'] ?? []), 'is_array'))),
                'other' => is_string($question['other'] ?? null) ? $question['other'] : null,
                'skipped' => ($question['skipped'] ?? false) === true,
            ], array_filter((array) ($stored['questions'] ?? []), 'is_array'))),
            'note' => is_string($stored['note'] ?? null) ? $stored['note'] : null,
            'leftToClaude' => ($stored['leftToClaude'] ?? false) === true,
            'cancelled' => ($stored['cancelled'] ?? false) === true,
        ];
    }

    /**
     * A stored channel card in the shape the thread reads, with every field checked.
     *
     * @param  array<string, mixed>  $card
     * @return Card
     */
    private static function channelCard(array $card): array
    {
        $text = fn (string $key): ?string => is_string($card[$key] ?? null) && $card[$key] !== '' ? $card[$key] : null;
        $channel = $card['channel'] ?? null;

        return [
            'channel' => in_array($channel, ['slack', 'linear', 'email', 'github'], true) ? $channel : 'email',
            'url' => $text('url'),
            'reference' => $text('reference'),
            'title' => $text('title'),
            'avatarUrl' => $text('avatarUrl'),
            'mentions' => array_values(array_filter((array) ($card['mentions'] ?? []), 'is_string')),
        ];
    }

    /**
     * Wraps each name a Slack message mentions in a `<mark data-mention>`, so the thread can highlight it.
     *
     * @param  array<string, mixed>|null  $card
     */
    private static function markMentions(string $html, ?array $card): string
    {
        return self::markNames($html, array_values(array_filter((array) ($card['mentions'] ?? []), 'is_string')));
    }

    /**
     * Wraps each `@name` of the rendered HTML in a `<mark data-mention>`, in one pass with the longest name first, so a
     * name typed twice, or a full name and its first name, is never marked twice. Only text between tags is marked,
     * never an attribute, and with the boundaries {@see ThreadComments} matches by: the `@` starts a text run or
     * follows a space, an opening bracket or a quote (`;` ends an escaped quote) or follows a run of bold or italic marks (`*`, `_`) that itself starts at one of those, never inside a code span, and no letter, digit or `/` follows
     * the name.
     *
     * @param  list<string>  $names
     */
    public static function markNames(string $html, array $names): string
    {
        $mentions = array_map(fn (string $name): string => preg_quote('@' . e($name), '/'), array_unique(array_filter($names, fn (string $name): bool => $name !== '')));

        if ($mentions === []) {
            return $html;
        }

        usort($mentions, fn (string $left, string $right): int => strlen($right) <=> strlen($left));
        $pattern = '/(?<![^\s(\[{"\'“‘;])([*_]*)((?:' . implode('|', $mentions) . '))(?![\p{L}\p{N}\/])/u';
        $parts = preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);

        if ($parts === false) {
            return $html;
        }

        $codeDepth = 0;

        return implode('', array_map(function (string $part) use ($pattern, &$codeDepth): string {
            if (str_starts_with($part, '<')) {
                $codeDepth = max(0, $codeDepth + (preg_match('/^<(?:code|pre)[\s>]/i', $part) === 1 ? 1 : 0) - (preg_match('/^<\/(?:code|pre)>/i', $part) === 1 ? 1 : 0));

                return $part;
            }

            return $codeDepth > 0 ? $part : (preg_replace_callback($pattern, fn (array $found): string => "{$found[1]}<mark data-mention>{$found[2]}</mark>", $part) ?? $part);
        }, $parts));
    }

    /**
     * The thread whose Claude wrote the request, named only for a reader who can see it.
     *
     * @return array{threadId: ?string, title: ?string}
     */
    private static function startedFrom(int $threadId, ?User $viewer): array
    {
        $from = Thread::query()->withoutGlobalScopes()->find($threadId);

        return $from !== null && app(ThreadAccess::class)->canSee($viewer, $from)
            ? ['threadId' => $from->public_id, 'title' => $from->title !== '' ? $from->title : $from->name]
            : ['threadId' => null, 'title' => null];
    }

    /**
     * A message that came from Slack, Linear or a GitHub review keeps its source once it is steered into a turn.
     *
     * @return array{via?: array{key: string, label: string, reference: null, url: null}, isReply?: true}
     */
    private static function channelReply(?string $pendingSource): array
    {
        $source = match ($pendingSource) {
            'slack' => ThreadSource::Slack,
            'linear' => ThreadSource::Linear,
            'github_review' => ThreadSource::Github,
            default => null,
        };

        return $source === null ? [] : ['via' => ['key' => $source->value, 'label' => $source->label(), 'reference' => null, 'url' => null], 'isReply' => true];
    }

    /**
     * The last event of the thread at `$at`. A cancelled message is still the person's message and stays in the
     * conversation where it was sent; Claude may have acted on it before its turn ended.
     */
    private static function sequenceAt(Thread $thread, ?CarbonInterface $at): ?int
    {
        if ($at === null) {
            return null;
        }

        $sequence = ThreadEvent::query()->where('thread_id', $thread->id)->where('created_at', '<=', $at)->orderByDesc('sequence')->value('sequence');

        return $sequence === null ? null : (int) $sequence;
    }

    /**
     * The place of a steer Claude has read that has no "started" event, as in older threads: after the events that were
     * there when Claude took it in, never before its turn. Event times are whole seconds, so this can be off by a reply.
     */
    private static function sequenceWhenSteered(Thread $thread, ThreadTurnMessage $row, ?int $turnSequence): ?int
    {
        if ($row->kind !== TurnMessageKind::Steer || ! in_array($row->state, [TurnMessageState::Started, TurnMessageState::Completed], true)) {
            return null;
        }

        return max($turnSequence, self::sequenceAt($thread, $row->pendingSteeringMessage->absorbed_at ?? $row->created_at));
    }

    /**
     * The place of a message that a lost runner took in, so that its start was never recorded: after the events that
     * were there when it was sent. Null when there were none, which makes it earlier history.
     */
    private static function sequenceWhenSent(Thread $thread, ThreadTurnMessage $row, TaskRun $run): ?int
    {
        if ((int) $run->getAttribute('restart_count') === 0 || ! in_array($row->state, [TurnMessageState::Started, TurnMessageState::Completed], true)) {
            return null;
        }

        return self::sequenceAt($thread, $row->created_at);
    }

    /**
     * The event sequence at which Claude took in each message, so the conversation places a message right before the
     * reply it started instead of with earlier history: a message's own "started" state, and each turn's start.
     *
     * @return array{messages: array<string, int>, turns: array<int, int>}
     */
    private static function readSequences(Thread $thread): array
    {
        $sequences = ['messages' => [], 'turns' => []];

        $events = ThreadEvent::query()
            ->where('thread_id', $thread->id)
            ->whereIn('type', ['message.state', 'turn'])
            ->orderBy('sequence')
            ->get(['type', 'sequence', 'payload']);

        foreach ($events as $event) {
            $payload = $event->payload;

            if ($event->type === 'message.state' && ($payload['state'] ?? null) === 'started' && is_string($payload['uuid'] ?? null)) {
                $sequences['messages'][$payload['uuid']] ??= $event->sequence;
            }

            if ($event->type === 'turn' && ($payload['state'] ?? null) === 'running' && is_int($payload['turnId'] ?? null)) {
                $sequences['turns'][$payload['turnId']] ??= $event->sequence;
            }
        }

        return $sequences;
    }

    /**
     * Who wrote a message and from where. The name is the first one known, else "Yak", so a message never shows "?".
     * A task from a channel carries the channel it came from; a reply is a follow-up that came from one.
     *
     * @return array{authorName: string, authorInitials: string, via: ?array{key: string, label: string, reference: ?string, url: ?string}, isReply: bool}
     */
    public static function author(?YakTask $task, ?string ...$names): array
    {
        $name = Arr::first($names, fn (?string $candidate): bool => filled($candidate)) ?? 'Yak';
        $origin = $task === null ? null : app(ThreadOrigin::class)->forRequest($task);
        $source = $origin['source'] ?? ThreadSource::Dashboard;

        return [
            'authorName' => $name,
            'authorInitials' => self::initials($name),
            'via' => $source === ThreadSource::Dashboard ? null : [
                'key' => $source->value,
                'label' => $source->label(),
                'reference' => $origin['source_reference'] ?? null,
                'url' => $origin['source_url'] ?? null,
            ],
            'isReply' => $task?->parent_task_id !== null && in_array($source, [ThreadSource::Slack, ThreadSource::Linear, ThreadSource::Sentry, ThreadSource::Github, ThreadSource::Email], true),
        ];
    }

    public static function initials(?string $name): string
    {
        $words = preg_split('/\s+/', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($words === []) {
            return '?';
        }

        return Str::upper(mb_substr($words[0], 0, 1) . (count($words) > 1 ? mb_substr(end($words), 0, 1) : ''));
    }
}
