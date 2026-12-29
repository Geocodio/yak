<?php

namespace App\Services\Threads\Notes;

use App\DataTransferObjects\ThreadMessageInput;
use App\DataTransferObjects\ThreadMessageResult;
use App\Enums\MessageDelivery;
use App\Enums\NoteState;
use App\Enums\NoteSurface;
use App\Enums\TurnState;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\CaptureAppNoteScreenshotJob;
use App\Models\Artifact;
use App\Models\PendingSteeringMessage;
use App\Models\TaskAttachment;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadApiResponse;
use App\Models\ThreadNote;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Devices\ShortLockWait;
use App\Services\SharedFiles\SharedFileIds;
use App\Services\Threads\ThreadEventPublisher;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadShowChanged;
use App\Support\AttachmentNumbering;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Notes people pin to lines of a diff or a source file. A note is stored as `Ready`, collected in the tray and sent
 * to Claude as one request; this class owns every change to a note's text and place in its life.
 */
class ThreadNotes
{
    /** The line every note set starts with in a prompt; person text can never produce it. */
    public const string SET_MARKER = '[Yak: note set from ';

    public const string ONLY_AUTHOR_SENTENCE = 'Only the person who wrote a note can change it.';

    public const string ALREADY_SENT_SENTENCE = 'This note was sent to Yak and can no longer change.';

    /** How old a sent set with no stored request must be before a later send gives its notes back. */
    private const int UNSTORED_SET_SECONDS = 120;

    /** How long a removed note can be put back; the list offers Undo for a shorter time, so a slow request still lands. */
    public const int UNDO_SECONDS = 30;

    public const string UNDO_TOO_LATE_SENTENCE = 'This note can no longer be put back.';

    public function __construct(private readonly ThreadEventPublisher $publisher) {}

    /**
     * Stores a ready note under the thread row lock: the author joins the thread's people first, so the note carries
     * their colour, and the next number comes from the thread, so a removed number is never reused. Files go with the
     * note and stay out of the conversation until the note is sent.
     *
     * @param  array{repo: string, path: string, side: 'old'|'new'|'file', startLine: int, endLine: int, lines: list<string>}|array{artifactId: string, version: int, yakId: ?string, selector: string, tag: string, text: string, elementPath?: ?string}|array{app?: ?string, path: string, selector: string, tag: string, text: string, elementPath?: ?string, frameWidth: int, rect: array{x: float|int|string, y: float|int|string, width: float|int|string, height: float|int|string}}|array{responseId: string}  $anchor
     * @param  list<UploadedFile>  $files
     *
     * @throws ThreadActionRefused
     */
    public function add(Thread $thread, User $author, string $body, NoteSurface $surface, array $anchor, array $files = []): ThreadNote
    {
        $startedSharedWork = false;
        $stored = $this->storedAnchor($thread, $surface, $anchor);

        $note = ShortLockWait::threadTransaction(function () use ($thread, $author, $body, $surface, $stored, &$startedSharedWork): ThreadNote {
            $locked = Thread::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($thread->id);

            if (! $locked->isOpen()) {
                throw ThreadActionRefused::because(ThreadActionRefused::THREAD_CLOSED, 'This thread is closed.');
            }

            if (! $locked->hasRepository()) {
                throw ThreadActionRefused::because(ThreadActionRefused::NO_REPOSITORY, ThreadActionRefused::NO_REPOSITORY_SENTENCE);
            }

            $hadSharedWork = $locked->hasSharedWork();
            app(ThreadParticipants::class)->record($locked, $author, now());
            $startedSharedWork = ! $hadSharedWork && $locked->hasSharedWork();

            $number = $locked->last_note_number + 1;
            $locked->forceFill(['last_note_number' => $number])->save();

            $note = ThreadNote::query()->create([
                'thread_id' => $locked->id,
                'author_user_id' => $author->id,
                'author_name' => $author->name,
                'number' => $number,
                'body' => $body,
                'surface' => $surface,
                'anchor' => $stored,
                'state' => NoteState::Ready,
            ]);

            $event = $this->publisher->record($locked->id, 'notes.changed', [], isStored: false);
            $note->forceFill(['event_sequence' => $event['sequence']])->save();

            return $note;
        });

        $this->publisher->flush();

        if ($files !== []) {
            $taskId = $thread->headTask()?->id;

            foreach ($files as $file) {
                TaskAttachment::storeUpload($file, ['yak_task_id' => $taskId, 'context' => TaskAttachment::CONTEXT_NOTE, 'thread_note_id' => $note->id, 'uploaded_by_user_id' => $author->id]);
            }
        }

        if ($startedSharedWork) {
            ThreadShowChanged::publish($thread->id);
        }

        if ($surface === NoteSurface::App) {
            CaptureAppNoteScreenshotJob::dispatch($note->id)->afterCommit();
        }

        return $note;
    }

    /**
     * The anchor as it is stored: a code note keeps its lines and their hash; a shared-file note keeps the file name
     * as the file has it now, the element's path from the page, and its `data-yak-id` again as `claudeYakId` when
     * Claude's own file carries that id (Yak adds ids only to its own copy, so Claude can find only its own).
     *
     * @param  array<string, mixed>  $anchor
     * @return array<string, mixed>
     */
    private function storedAnchor(Thread $thread, NoteSurface $surface, array $anchor): array
    {
        return match ($surface) {
            NoteSurface::Code => [
                'repo' => $anchor['repo'],
                'path' => $anchor['path'],
                'side' => $anchor['side'],
                'startLine' => $anchor['startLine'],
                'endLine' => $anchor['endLine'],
                'linesHash' => sha1(implode("\n", $anchor['lines'])),
                'lines' => $anchor['lines'],
            ],
            NoteSurface::SharedFile => $this->storedSharedFileAnchor($thread, $anchor),
            NoteSurface::ApiResponse => $this->storedApiResponseAnchor($thread, (string) $anchor['responseId']),
            NoteSurface::App => (isset($anchor['app']) ? ['app' => (string) $anchor['app']] : []) + [
                'path' => (string) $anchor['path'],
                'selector' => (string) $anchor['selector'],
                'tag' => (string) $anchor['tag'],
                'text' => (string) $anchor['text'],
                'elementPath' => isset($anchor['elementPath']) ? (string) $anchor['elementPath'] : null,
                'frameWidth' => (int) $anchor['frameWidth'],
                'rect' => [
                    'x' => $anchor['rect']['x'] + 0,
                    'y' => $anchor['rect']['y'] + 0,
                    'width' => $anchor['rect']['width'] + 0,
                    'height' => $anchor['rect']['height'] + 0,
                ],
                'screenshotAttachmentId' => null,
            ],
        };
    }

    /**
     * What the response looked like when the note was left: the browser sends only the id.
     *
     * @return array{responseId: string, requestName: string, method: string, path: string, status: ?int, codeFingerprint: ?string}
     */
    private function storedApiResponseAnchor(Thread $thread, string $responseId): array
    {
        $response = ThreadApiResponse::query()->notBaseBranch()->with('request:id,name')->whereIn('thread_id', $thread->idsWithSubThreads())->whereHas('request', fn ($query) => $query->where('is_kept', true))->where('public_id', $responseId)->firstOrFail();

        return [
            'responseId' => $response->public_id,
            'requestName' => (string) $response->request?->name,
            'method' => $response->method,
            'path' => $response->path,
            'status' => $response->status,
            'codeFingerprint' => $response->code_fingerprint,
        ];
    }

    /**
     * @param  array<string, mixed>  $anchor
     * @return array{artifactId: string, fileName: string, version: int, yakId: ?string, selector: string, tag: string, text: string, elementPath: ?string, claudeYakId: ?string}
     */
    private function storedSharedFileAnchor(Thread $thread, array $anchor): array
    {
        $file = Artifact::query()->shared()->where('public_id', $anchor['artifactId'])->whereIn('yak_task_id', $thread->tasks()->select('id'))->first(['filename', 'disk_path']);
        $yakId = isset($anchor['yakId']) ? (string) $anchor['yakId'] : null;
        $isReadable = $file !== null && $yakId !== null && Storage::disk('artifacts')->exists((string) $file->disk_path)
            && Storage::disk('artifacts')->size((string) $file->disk_path) <= SharedFileIds::MAX_BYTES;
        $claudesFile = $isReadable ? Storage::disk('artifacts')->get((string) $file->disk_path) : null;

        return [
            'artifactId' => (string) $anchor['artifactId'],
            'fileName' => (string) $file?->filename,
            'version' => (int) $anchor['version'],
            'yakId' => $yakId,
            'selector' => (string) $anchor['selector'],
            'tag' => (string) $anchor['tag'],
            'text' => (string) $anchor['text'],
            'elementPath' => isset($anchor['elementPath']) ? (string) $anchor['elementPath'] : null,
            'claudeYakId' => $yakId !== null && is_string($claudesFile) && SharedFileIds::hasId($claudesFile, $yakId) ? $yakId : null,
        ];
    }

    /**
     * Sends every ready note of the thread, a teammate's too, as one request that waits for its turn: a note set never
     * steers Claude, never answers its question and never clears the sender's draft. Under the thread lock a send key
     * that was seen before moves no note, so a repeat never marks a note readied in between as sent; a send the thread
     * refuses, or one that stored no request, puts its notes back to ready. With `$onlyIds` the set is those notes: one for "Send now",
     * the ones of a failed turn for Retry.
     * The files of the notes go with the request, labelled after the conversation's earlier files.
     *
     * @param  list<int>|null  $onlyIds
     *
     * @throws ThreadActionRefused
     */
    public function send(Thread $thread, User $sender, string $sendKey, ?array $onlyIds = null): ThreadMessageResult
    {
        $attachmentIds = [];
        $card = ShortLockWait::threadTransaction(function () use ($thread, $sendKey, $onlyIds, &$attachmentIds): ?array {
            Thread::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($thread->id);

            if (ThreadNote::query()->where('thread_id', $thread->id)->where('send_key', $sendKey)->exists() || $this->requestExists($thread, $sendKey)) {
                return null;
            }

            $this->giveBackUnstoredSets($thread);

            $ready = ThreadNote::query()->where('thread_id', $thread->id)->where('state', NoteState::Ready)->when($onlyIds !== null, fn ($query) => $query->whereKey($onlyIds))->orderBy('number')->lockForUpdate()->get();

            if ($ready->isEmpty()) {
                throw new ThreadActionRefused('nothing_to_send', 'There are no notes to send.', [], 409);
            }

            ThreadNote::query()->whereKey($ready->modelKeys())->update(['state' => NoteState::Sent, 'send_key' => $sendKey, 'sent_at' => now()]);
            $references = $this->labelAttachments($thread, $ready);
            $attachmentIds = array_keys($references);

            return NoteSetText::card($ready, $references);
        });

        if ($card === null) {
            return new ThreadMessageResult('sent', null, null);
        }

        $this->publishChange($thread->id);

        try {
            $result = app(ThreadMessageSender::class)->send($thread, $sender, new ThreadMessageInput(
                text: NoteSetText::forPeople($card),
                model: null,
                intent: null,
                sendKey: $sendKey,
                delivery: MessageDelivery::AfterTurn,
                storeAttachments: $attachmentIds === [] ? null : fn (ThreadTurnMessage|PendingSteeringMessage $message) => $this->moveAttachments($thread, $attachmentIds, $message),
                noteSet: $card,
            ));
        } catch (ThreadActionRefused $refusal) {
            $this->putBackToReady($thread, $sendKey);

            throw $refusal;
        } catch (Throwable $exception) {
            // A failure after the request was stored leaves the notes sent: the request exists and will run.
            if (! $this->requestExists($thread, $sendKey)) {
                $this->putBackToReady($thread, $sendKey);
            }

            throw $exception;
        }

        if (! $this->requestExists($thread, $sendKey)) {
            $this->putBackToReady($thread, $sendKey);
        }

        return $result;
    }

    /**
     * Labels the files of the notes being sent after every file the conversation already has, in note order, and
     * answers with each file's label by its id. A set sent again after its turn failed gets fresh labels.
     *
     * @param  Collection<int, ThreadNote>  $notes
     * @return array<int, array{noteId: int, reference: string}>
     */
    private function labelAttachments(Thread $thread, Collection $notes): array
    {
        $attachments = TaskAttachment::query()->withoutGlobalScopes()->whereIn('thread_note_id', $notes->pluck('id'))->orderBy('id')->get(['id', 'thread_note_id', 'mime_type']);

        if ($attachments->isEmpty()) {
            return [];
        }

        $number = $thread->tasks()->exists() ? AttachmentNumbering::nextNumberFor($thread->messagesRootTask()->conversation()) : 1;
        $byNote = $attachments->groupBy('thread_note_id');
        $references = [];

        foreach ($notes as $note) {
            foreach ($byNote->get($note->id) ?? [] as $attachment) {
                $reference = ($attachment->isImage() ? 'Image' : 'File') . ' #' . $number++;
                TaskAttachment::query()->withoutGlobalScopes()->whereKey($attachment->id)->update(['reference' => $reference]);
                $references[$attachment->id] = ['noteId' => $note->id, 'reference' => $reference];
            }
        }

        return $references;
    }

    /**
     * Puts the files of a sent set on the request it became, the way a message's own files are kept, so the turn that
     * reads the set stages them and the conversation shows them under it.
     *
     * @param  list<int>  $attachmentIds
     */
    private function moveAttachments(Thread $thread, array $attachmentIds, ThreadTurnMessage|PendingSteeringMessage $message): void
    {
        if (! $message->exists) {
            return;
        }

        TaskAttachment::query()->withoutGlobalScopes()->whereKey($attachmentIds)->update($message instanceof ThreadTurnMessage
            ? ['context' => TaskAttachment::CONTEXT_REQUEST, 'yak_task_id' => $thread->headTask()?->id, 'thread_turn_message_id' => $message->id, 'pending_steering_message_id' => null]
            : ['context' => TaskAttachment::CONTEXT_REQUEST, 'thread_turn_message_id' => null, 'pending_steering_message_id' => $message->id]);
    }

    /**
     * Gives back to ready the notes of a set whose request was never stored (the process ended between marking the
     * notes sent and storing the request). Only a set older than the age gate counts, so a send in flight is safe.
     */
    private function giveBackUnstoredSets(Thread $thread): void
    {
        $sendKeys = ThreadNote::query()
            ->where('thread_id', $thread->id)
            ->where('state', NoteState::Sent)
            ->where('sent_at', '<', now()->subSeconds(self::UNSTORED_SET_SECONDS))
            ->distinct()
            ->pluck('send_key');

        foreach ($sendKeys as $sendKey) {
            if ($sendKey !== null && ! $this->requestStoredAnywhere($sendKey)) {
                ThreadNote::query()->where('thread_id', $thread->id)->where('send_key', $sendKey)->where('state', NoteState::Sent)
                    ->update(['state' => NoteState::Ready, 'send_key' => null, 'sent_at' => null]);
            }
        }
    }

    /**
     * Whether any request carries this send key, in any thread: after `/clear` a set runs in a later thread.
     */
    private function requestStoredAnywhere(string $sendKey): bool
    {
        return PendingSteeringMessage::query()->where('send_key', $sendKey)->exists()
            || ThreadTurnMessage::query()->where('send_key', $sendKey)->exists();
    }

    /**
     * Records Claude's outcome for one note of the set the run reads. Only a note of this run's own set counts, and
     * only while it is sent (or already answered, so Claude can correct itself); the note keeps its own thread, which
     * after `/clear` is an earlier one.
     */
    public function reportOutcome(TaskRun $run, int $number, string $outcome, string $summary): bool
    {
        $noteIds = $this->noteIdsOf($run);

        if ($noteIds === []) {
            return false;
        }

        $note = ThreadNote::query()->whereKey($noteIds)->where('number', $number)->whereIn('state', [NoteState::Sent, NoteState::Done])->first();

        if ($note === null) {
            return false;
        }

        $note->forceFill([
            'state' => NoteState::Done,
            'outcome' => $outcome,
            'outcome_summary' => $summary,
            'outcome_task_run_id' => $run->id,
            'answered_at' => now(),
        ])->save();
        $this->publishChange($note->thread_id);

        return true;
    }

    /**
     * Settles the notes of the set a turn read when the turn ends. A completed turn answers every note Claude did not
     * report on (done, with no outcome). Any other end, also one on an error of the API, gives them back so a person can
     * send them again. A turn that read no note set costs no query.
     */
    public function settleAtTurnEnd(TaskRun $run, TurnState $to): void
    {
        if (! str_contains((string) $run->prompt, self::SET_MARKER)) {
            return;
        }

        $sent = ThreadNote::query()->whereKey($this->noteIdsOf($run))->where('state', NoteState::Sent);
        $threadIds = (clone $sent)->get(['thread_id'])->map(fn (ThreadNote $note): int => $note->thread_id)->unique()->values();

        if ($threadIds->isEmpty()) {
            return;
        }

        if ($to === TurnState::Completed && ! $run->endedInError()) {
            $sent->update(['state' => NoteState::Done, 'answered_at' => now()]);
        } else {
            $sent->update(['state' => NoteState::Ready, 'send_key' => null, 'sent_at' => null]);
        }

        $this->publishAfterCommit($threadIds);
    }

    /**
     * The notes that the run read as a set and that are ready again because it failed.
     *
     * @return list<int>
     */
    public function readyIdsOf(Thread $thread, TaskRun $run): array
    {
        return array_values(ThreadNote::query()->where('thread_id', $thread->id)->whereKey($this->noteIdsOf($run))->where('state', NoteState::Ready)->pluck('id')->all());
    }

    /**
     * Gives the notes of a waiting set that was withdrawn back to ready.
     */
    public function returnToReady(PendingSteeringMessage $request): void
    {
        $ids = array_column($request->note_set['notes'] ?? [], 'id');
        $sent = ThreadNote::query()->whereKey($ids)->where('state', NoteState::Sent);
        $threadIds = (clone $sent)->get(['thread_id'])->map(fn (ThreadNote $note): int => $note->thread_id)->unique()->values();

        if ($threadIds->isEmpty()) {
            return;
        }

        $sent->update(['state' => NoteState::Ready, 'send_key' => null, 'sent_at' => null]);
        $this->publishAfterCommit($threadIds);
    }

    /**
     * @param  Collection<int, int>  $threadIds
     */
    private function publishAfterCommit(Collection $threadIds): void
    {
        DB::afterCommit(function () use ($threadIds): void {
            foreach ($threadIds as $threadId) {
                $this->publishChange($threadId);
            }
        });
    }

    /**
     * The ids of the notes on the cards of the run's own messages.
     *
     * @return list<int>
     */
    private function noteIdsOf(TaskRun $run): array
    {
        $ids = [];

        foreach (ThreadTurnMessage::query()->where('task_run_id', $run->id)->whereNotNull('note_set')->pluck('note_set') as $card) {
            foreach ($card['notes'] ?? [] as $entry) {
                $ids[] = $entry['id'];
            }
        }

        return $ids;
    }

    /**
     * @throws ThreadActionRefused
     */
    public function update(ThreadNote $note, User $actor, string $body): ThreadNote
    {
        $this->assertIsAuthor($note, $actor);
        $this->assertChanged($this->changeable($note)->update(['body' => $body]));

        $note->forceFill(['body' => $body])->syncOriginal();
        $this->publishChange($note->thread_id);

        return $note;
    }

    /**
     * @throws ThreadActionRefused
     */
    public function remove(ThreadNote $note, User $actor): void
    {
        $this->assertIsAuthor($note, $actor);
        $this->assertChanged($this->changeable($note)->delete());
        Cache::put($this->undoKey($note->thread_id, $note->id), $note->getAttributes(), self::UNDO_SECONDS);
        // The prune of a removed note's files counts the undo window from here.
        TaskAttachment::query()->withoutGlobalScopes()->where('thread_note_id', $note->id)->update(['updated_at' => now()]);

        $this->publishChange($note->thread_id);
    }

    /**
     * Puts a note its author removed moments ago back as it was, with its id and number. Numbers are never handed out
     * twice, so the number is still free. A note removed before a Send comes back ready for the next one. An app note
     * whose picture was not taken yet is pictured again.
     *
     * @throws ThreadActionRefused
     */
    public function restore(Thread $thread, int $noteId, User $actor): ThreadNote
    {
        if (! $thread->isOpen()) {
            throw ThreadActionRefused::because(ThreadActionRefused::THREAD_CLOSED, 'This thread is closed.');
        }

        $key = $this->undoKey($thread->id, $noteId);
        /** @var array<string, mixed>|null $attributes */
        $attributes = Cache::get($key);

        if (! is_array($attributes) || (int) ($attributes['author_user_id'] ?? 0) !== $actor->id || ThreadNote::query()->whereKey($noteId)->exists()) {
            throw new ThreadActionRefused('undo_too_late', self::UNDO_TOO_LATE_SENTENCE, [], 410);
        }

        ThreadNote::query()->insert($attributes);
        Cache::forget($key);
        $this->publishChange($thread->id);
        $note = ThreadNote::query()->findOrFail($noteId);

        if ($note->surface === NoteSurface::App && $note->appAnchor()['screenshotAttachmentId'] === null) {
            CaptureAppNoteScreenshotJob::dispatch($note->id);
        }

        return $note;
    }

    private function undoKey(int $threadId, int $noteId): string
    {
        return "thread-notes:{$threadId}:removed:{$noteId}";
    }

    private function putBackToReady(Thread $thread, string $sendKey): void
    {
        DB::transaction(fn () => ThreadNote::query()
            ->where('thread_id', $thread->id)
            ->where('send_key', $sendKey)
            ->where('state', NoteState::Sent)
            ->update(['state' => NoteState::Ready, 'send_key' => null, 'sent_at' => null]));

        $this->publishChange($thread->id);
    }

    /**
     * Whether a request carrying this send key was stored: still waiting, or already read by a turn.
     */
    private function requestExists(Thread $thread, string $sendKey): bool
    {
        return PendingSteeringMessage::query()->where('root_task_id', $thread->messagesRootTaskOrNull()?->id)->where('send_key', $sendKey)->exists()
            || ThreadTurnMessage::query()->where('send_key', $sendKey)->whereIn('task_run_id', $thread->runs()->select('id'))->exists();
    }

    /**
     * Tells every open page that the notes changed. The event carries nothing and is never stored: a page that
     * missed it reads the notes again when it opens.
     */
    public function publishChange(int $threadId): void
    {
        $this->publisher->append($threadId, 'notes.changed', [], isStored: false);
    }

    /**
     * @throws ThreadActionRefused
     */
    private function assertIsAuthor(ThreadNote $note, User $actor): void
    {
        if ($note->author_user_id === null || $note->author_user_id !== $actor->id) {
            throw new ThreadActionRefused('not_your_note', self::ONLY_AUTHOR_SENTENCE, [], 403);
        }
    }

    /**
     * The note while it is still its author's to change: ready or outdated. Edit and remove write through this
     * condition in one statement, so a send that wins the race leaves nothing to write.
     *
     * @return Builder<ThreadNote>
     */
    private function changeable(ThreadNote $note): Builder
    {
        return ThreadNote::query()->whereKey($note->id)->whereIn('state', [NoteState::Ready, NoteState::Outdated]);
    }

    /**
     * @throws ThreadActionRefused
     */
    private function assertChanged(int $rows): void
    {
        if ($rows === 0) {
            throw new ThreadActionRefused('note_sent', self::ALREADY_SENT_SENTENCE, [], 409);
        }
    }
}
