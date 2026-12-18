<?php

namespace App\Http\Resources;

use App\Enums\NoteState;
use App\Enums\NoteSurface;
use App\Models\PendingSteeringMessage;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\ThreadApiResponse;
use App\Models\ThreadNote;
use App\Models\User;
use Closure;

/**
 * The notes of a thread as its page reads them. Mirrored by `ThreadNotesResponse` in resources/js/types/thread-notes.ts.
 *
 * @phpstan-type ThreadNoteItem array{id: int, number: int, state: string, surface: string, anchor: array{repo: string, path: string, side: string, startLine: int, endLine: int, lines: list<string>}|array{artifactId: string, fileName: string, version: int, yakId: ?string, selector: string, tag: string, text: string}|array{app: ?string, path: string, selector: string, tag: string, text: string, frameWidth: int, screenshotUrl: ?string}|array{responseId: string, requestId: ?string, threadId: ?string, requestName: string, method: string, path: string, status: ?int}, body: string, isMine: bool, canEdit: bool, author: array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int}|null, sendKey: ?string, sentAt: ?string, answeredAt: ?string, outcome: string|null, outcomeSummary: ?string, createdAt: string, attachments: list<array{id: int, name: string, reference: ?string, url: string, mimeType: string, size: int, isImage: bool, previewKind: ?string, downloadUrl: string}>}
 */
final class ThreadNotesData
{
    /** The most notes one answer carries; older ones stay stored. */
    public const int LIMIT = 200;

    /**
     * A thread nobody pinned a note to answers from its own row, without a query. `waitingSendKeys` names the
     * requests that still wait in the queue, so the tray can tell "waiting" from "working".
     *
     * @return array{notes: list<ThreadNoteItem>, waitingSendKeys: list<string>}
     */
    public static function for(Thread $thread, User $viewer): array
    {
        if ($thread->last_note_number === 0) {
            return ['notes' => [], 'waitingSendKeys' => []];
        }

        $notes = ThreadNote::query()->where('thread_id', $thread->id)->orderByDesc('number')->limit(self::LIMIT)->get()->reverse()->values();
        $resolver = self::authorResolver($thread, array_values($notes->all()));
        $requestIds = self::requestIds($notes->all());
        $attachments = self::attachments($notes->all());

        $waiting = [];

        if ($notes->contains(fn (ThreadNote $note): bool => $note->state === NoteState::Sent)) {
            foreach (PendingSteeringMessage::queuedRequestsFor($thread)->whereNotNull('note_set')->pluck('send_key') as $sendKey) {
                if (is_string($sendKey) && $sendKey !== '') {
                    $waiting[] = $sendKey;
                }
            }
        }

        return [
            'notes' => array_values($notes->map(fn (ThreadNote $note): array => self::item($note, $viewer, $resolver, $requestIds, $attachments))->all()),
            'waitingSendKeys' => $waiting,
        ];
    }

    /**
     * One note, for a route that answers with the note it just changed.
     *
     * @return ThreadNoteItem
     */
    public static function itemFor(Thread $thread, ThreadNote $note, User $viewer): array
    {
        return self::item($note, $viewer, self::authorResolver($thread, [$note]), self::requestIds([$note]), self::attachments([$note]));
    }

    /**
     * Names show only once the thread has shared work: alone, notes are numbered and neutral and no author is read.
     *
     * @param  list<ThreadNote>  $notes
     * @return Closure(ThreadNote): ?array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int}
     */
    private static function authorResolver(Thread $thread, array $notes): Closure
    {
        if (! $thread->hasSharedWork()) {
            return fn (ThreadNote $note): ?array => null;
        }

        $resolve = PersonRefData::resolver($thread);
        $users = User::query()->whereKey(collect($notes)->pluck('author_user_id')->filter()->unique()->all())->get()->keyBy('id');

        return fn (ThreadNote $note): ?array => $resolve($users->get($note->author_user_id), $note->author_name, $note->author_user_id);
    }

    /**
     * @return array{repo: string, path: string, side: string, startLine: int, endLine: int, lines: list<string>}
     */
    private static function codeAnchor(ThreadNote $note): array
    {
        $anchor = $note->codeAnchor();

        return ['repo' => $anchor['repo'], 'path' => $anchor['path'], 'side' => $anchor['side'], 'startLine' => $anchor['startLine'], 'endLine' => $anchor['endLine'], 'lines' => $anchor['lines']];
    }

    /**
     * @return array{artifactId: string, fileName: string, version: int, yakId: ?string, selector: string, tag: string, text: string}
     */
    private static function sharedFileAnchor(ThreadNote $note): array
    {
        $anchor = $note->sharedFileAnchor();

        return ['artifactId' => $anchor['artifactId'], 'fileName' => $anchor['fileName'], 'version' => $anchor['version'], 'yakId' => $anchor['yakId'], 'selector' => $anchor['selector'], 'tag' => $anchor['tag'], 'text' => $anchor['text']];
    }

    /**
     * The page, the element and the address of the picture of the page once it exists. The picture's address is built
     * from the id the anchor holds, so listing notes never reads attachments.
     *
     * @return array{app: ?string, path: string, selector: string, tag: string, text: string, frameWidth: int, screenshotUrl: ?string}
     */
    private static function appAnchor(ThreadNote $note): array
    {
        $anchor = $note->appAnchor();
        $screenshotId = $anchor['screenshotAttachmentId'];

        return [
            'app' => $anchor['app'],
            'path' => $anchor['path'],
            'selector' => $anchor['selector'],
            'tag' => $anchor['tag'],
            'text' => $anchor['text'],
            'frameWidth' => $anchor['frameWidth'],
            'screenshotUrl' => $screenshotId === null ? null : TaskAttachment::urlFor($screenshotId),
        ];
    }

    /**
     * The request that holds each noted response now and the thread that owns it (the page's or a sub-thread's), by the
     * response's public id: one query for the whole answer. A response that was deleted has no entry.
     *
     * @param  array<int, ThreadNote>  $notes
     * @return array<string, array{requestId: string, threadId: string, app: string}>
     */
    private static function requestIds(array $notes): array
    {
        $responseIds = collect($notes)->filter(fn (ThreadNote $note): bool => $note->surface === NoteSurface::ApiResponse)->map(fn (ThreadNote $note): string => $note->apiResponseAnchor()['responseId'])->all();

        if ($responseIds === []) {
            return [];
        }

        return ThreadApiResponse::query()->notBaseBranch()->with(['request:id,public_id,app', 'thread' => fn ($query) => $query->withoutGlobalScopes()->select(['id', 'public_id'])])->whereIn('public_id', $responseIds)->get(['public_id', 'thread_id', 'thread_api_request_id'])
            ->filter(fn (ThreadApiResponse $response): bool => $response->request !== null && $response->thread !== null)
            ->mapWithKeys(fn (ThreadApiResponse $response): array => [$response->public_id => ['requestId' => (string) $response->request?->public_id, 'threadId' => (string) $response->thread?->public_id, 'app' => (string) $response->request?->app]])->all();
    }

    /**
     * The files people attached to the notes, by note id: one query for the whole answer.
     *
     * @param  array<int, ThreadNote>  $notes
     * @return array<int, list<array{id: int, name: string, reference: ?string, url: string, mimeType: string, size: int, isImage: bool, previewKind: 'image'|'video'|'audio'|'pdf'|'text'|null, downloadUrl: string}>>
     */
    private static function attachments(array $notes): array
    {
        $byNote = [];

        foreach (TaskAttachment::query()->whereIn('thread_note_id', array_map(fn (ThreadNote $note): int => $note->id, $notes))->orderBy('id')->get() as $attachment) {
            $byNote[(int) $attachment->getAttribute('thread_note_id')][] = AttachmentData::from($attachment);
        }

        return $byNote;
    }

    /**
     * @param  array<string, array{requestId: string, threadId: string, app: string}>  $requestIds
     * @return array{responseId: string, requestId: ?string, threadId: ?string, app: ?string, requestName: string, method: string, path: string, status: ?int}
     */
    private static function apiResponseAnchor(ThreadNote $note, array $requestIds): array
    {
        $anchor = $note->apiResponseAnchor();

        return ['responseId' => $anchor['responseId'], 'requestId' => $requestIds[$anchor['responseId']]['requestId'] ?? null, 'threadId' => $requestIds[$anchor['responseId']]['threadId'] ?? null, 'app' => $requestIds[$anchor['responseId']]['app'] ?? null, 'requestName' => $anchor['requestName'], 'method' => $anchor['method'], 'path' => $anchor['path'], 'status' => $anchor['status']];
    }

    /**
     * @param  Closure(ThreadNote): ?array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int}  $author
     * @param  array<string, array{requestId: string, threadId: string, app: string}>  $requestIds
     * @param  array<int, list<array{id: int, name: string, reference: ?string, url: string, mimeType: string, size: int, isImage: bool, previewKind: 'image'|'video'|'audio'|'pdf'|'text'|null, downloadUrl: string}>>  $attachments
     * @return ThreadNoteItem
     */
    private static function item(ThreadNote $note, User $viewer, Closure $author, array $requestIds, array $attachments): array
    {
        $isMine = $note->author_user_id !== null && $note->author_user_id === $viewer->id;

        return [
            'id' => $note->id,
            'number' => $note->number,
            'state' => $note->state->value,
            'surface' => $note->surface->value,
            'anchor' => match ($note->surface) {
                NoteSurface::Code => self::codeAnchor($note),
                NoteSurface::SharedFile => self::sharedFileAnchor($note),
                NoteSurface::App => self::appAnchor($note),
                NoteSurface::ApiResponse => self::apiResponseAnchor($note, $requestIds),
            },
            'body' => $note->body,
            'isMine' => $isMine,
            'canEdit' => $isMine && in_array($note->state, [NoteState::Ready, NoteState::Outdated], true),
            'author' => $author($note),
            'sendKey' => $note->send_key,
            'sentAt' => $note->sent_at?->toIso8601String(),
            'answeredAt' => $note->answered_at?->toIso8601String(),
            'outcome' => $note->outcome,
            'outcomeSummary' => $note->outcome_summary,
            'createdAt' => $note->created_at->toIso8601String(),
            'attachments' => $attachments[$note->id] ?? [],
        ];
    }
}
