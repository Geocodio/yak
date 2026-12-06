<?php

namespace App\Services\Threads\Notes;

use App\Enums\NoteState;
use App\Enums\NoteSurface;
use App\Exceptions\ThreadActionRefused;
use App\Models\Thread;
use App\Models\ThreadNote;
use App\Models\User;
use App\Services\Devices\ShortLockWait;
use App\Services\Threads\ThreadEventPublisher;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadShowChanged;

/**
 * Notes people pin to lines of a diff or a source file. A note is stored as `Ready`, collected in the tray and sent
 * to Claude as one request; this class owns every change to a note's text and place in its life.
 */
class ThreadNotes
{
    /** The line every note set starts with in a prompt; person text can never produce it. */
    public const string SET_MARKER = '[Yak: note set from ';

    public const string ONLY_AUTHOR_SENTENCE = 'Only the person who wrote a note can change it.';

    public const string ALREADY_SENT_SENTENCE = 'This note was sent to Claude and can no longer change.';

    public function __construct(private readonly ThreadEventPublisher $publisher) {}

    /**
     * Stores a ready note under the thread row lock: the author joins the thread's people first, so the note carries
     * their colour, and the next number comes from the thread, so a removed number is never reused.
     *
     * @param  array{repo: string, path: string, side: 'old'|'new'|'file', startLine: int, endLine: int, lines: list<string>}  $anchor
     *
     * @throws ThreadActionRefused
     */
    public function add(Thread $thread, User $author, string $body, NoteSurface $surface, array $anchor): ThreadNote
    {
        $startedSharedWork = false;

        $note = ShortLockWait::threadTransaction(function () use ($thread, $author, $body, $surface, $anchor, &$startedSharedWork): ThreadNote {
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

            $lines = $anchor['lines'];

            $note = ThreadNote::query()->create([
                'thread_id' => $locked->id,
                'author_user_id' => $author->id,
                'author_name' => $author->name,
                'number' => $number,
                'body' => $body,
                'surface' => $surface,
                'anchor' => [
                    'repo' => $anchor['repo'],
                    'path' => $anchor['path'],
                    'side' => $anchor['side'],
                    'startLine' => $anchor['startLine'],
                    'endLine' => $anchor['endLine'],
                    'linesHash' => sha1(implode("\n", $lines)),
                    'lines' => $lines,
                ],
                'state' => NoteState::Ready,
            ]);

            $event = $this->publisher->record($locked->id, 'notes.changed', [], isStored: false);
            $note->forceFill(['event_sequence' => $event['sequence']])->save();

            return $note;
        });

        $this->publisher->flush();

        if ($startedSharedWork) {
            ThreadShowChanged::publish($thread->id);
        }

        return $note;
    }

    /**
     * @throws ThreadActionRefused
     */
    public function update(ThreadNote $note, User $actor, string $body): ThreadNote
    {
        $this->assertCanChange($note, $actor);

        $note->forceFill(['body' => $body])->save();
        $this->publishChange($note->thread_id);

        return $note;
    }

    /**
     * @throws ThreadActionRefused
     */
    public function remove(ThreadNote $note, User $actor): void
    {
        $this->assertCanChange($note, $actor);

        $note->delete();
        $this->publishChange($note->thread_id);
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
     * Only the author, and only while the note is still theirs to change: ready or outdated. The state is read again
     * under the note's own row lock, so a send that wins the race is not overwritten.
     *
     * @throws ThreadActionRefused
     */
    private function assertCanChange(ThreadNote $note, User $actor): void
    {
        if ($note->author_user_id === null || $note->author_user_id !== $actor->id) {
            throw new ThreadActionRefused('not_your_note', self::ONLY_AUTHOR_SENTENCE, [], 403);
        }

        $state = ThreadNote::query()->whereKey($note->id)->value('state');

        if (! in_array($state, [NoteState::Ready, NoteState::Outdated], true)) {
            throw new ThreadActionRefused('note_sent', self::ALREADY_SENT_SENTENCE, [], 409);
        }
    }
}
