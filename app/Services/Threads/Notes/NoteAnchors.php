<?php

namespace App\Services\Threads\Notes;

use App\Enums\FileScope;
use App\Enums\NoteState;
use App\Enums\NoteSurface;
use App\Models\Thread;
use App\Models\ThreadNote;
use App\Services\Threads\Files\SandboxFiles;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Keeps a note on the lines it was pinned to when Claude changes the file: the stored lines are looked for near
 * where they were. A ready note whose lines are gone turns outdated; a note that was already sent keeps its place,
 * because Claude read it as it was.
 */
class NoteAnchors
{
    /** How far from its old place a block of lines may have moved and still be the same lines. */
    public const int NEARBY_LINES = 200;

    public function __construct(
        private readonly SandboxFiles $files,
        private readonly ThreadNotes $notes,
    ) {}

    /**
     * The anchor unchanged when its lines are still where it points, else moved to the exact match of the whole block
     * nearest to the old place (the earlier one on a tie), else null.
     *
     * @param  array{repo: string, path: string, side: 'old'|'new'|'file', startLine: int, endLine: int, linesHash: string, lines: list<string>}  $anchor
     * @param  list<string>  $fileLines
     * @return array{repo: string, path: string, side: 'old'|'new'|'file', startLine: int, endLine: int, linesHash: string, lines: list<string>}|null
     */
    public static function relocateCode(array $anchor, array $fileLines): ?array
    {
        $block = $anchor['lines'];
        $count = count($block);

        if ($count === 0) {
            return null;
        }

        $lastStart = count($fileLines) - $count + 1;
        $isAt = fn (int $start): bool => $start >= 1 && $start <= $lastStart && array_slice($fileLines, $start - 1, $count) === $block;

        if ($isAt($anchor['startLine'])) {
            return $anchor;
        }

        for ($distance = 1; $distance <= self::NEARBY_LINES; $distance++) {
            foreach ([$anchor['startLine'] - $distance, $anchor['startLine'] + $distance] as $start) {
                if ($isAt($start)) {
                    return [...$anchor, 'startLine' => $start, 'endLine' => $start + $count - 1];
                }
            }
        }

        return null;
    }

    /**
     * Re-reads the files the thread's notes point at and moves or outdates the notes. A thread that never had a note
     * costs no query on notes; a file that cannot be read leaves its notes as they are.
     */
    public function refresh(Thread $thread): void
    {
        if ($thread->last_note_number === 0) {
            return;
        }

        $notes = ThreadNote::query()
            ->where('thread_id', $thread->id)
            ->whereIn('state', [NoteState::Ready, NoteState::Sent, NoteState::Done])
            ->where('surface', NoteSurface::Code)
            ->get()
            ->filter(fn (ThreadNote $note): bool => in_array($note->codeAnchor()['side'], ['new', 'file'], true) && $note->codeAnchor()['repo'] === $thread->repo);

        $hasChanged = false;

        foreach ($notes->groupBy(fn (ThreadNote $note): string => $note->codeAnchor()['path']) as $path => $notesOfPath) {
            $fileLines = $this->linesOf($thread, (string) $path);

            if ($fileLines === null) {
                continue;
            }

            foreach ($notesOfPath as $note) {
                $hasChanged = $this->settle($note, $fileLines) || $hasChanged;
            }
        }

        if ($hasChanged) {
            $this->notes->publishChange($thread->id);
        }
    }

    /**
     * Outdates a note only while it is still ready in the database: the files are read after the notes were loaded,
     * and a note sent in between keeps its state.
     *
     * @param  list<string>  $fileLines
     */
    private function settle(ThreadNote $note, array $fileLines): bool
    {
        $moved = match ($note->surface) {
            NoteSurface::Code => self::relocateCode($note->codeAnchor(), $fileLines),
            NoteSurface::SharedFile => $note->anchor,
        };

        if ($moved === null) {
            if ($note->state !== NoteState::Ready) {
                return false;
            }

            return ThreadNote::query()->whereKey($note->id)->where('state', NoteState::Ready)->update(['state' => NoteState::Outdated]) > 0;
        }

        if ($moved === $note->anchor) {
            return false;
        }

        $note->forceFill(['anchor' => $moved])->save();

        return true;
    }

    /**
     * The lines of the file as it is in the sandbox now; an empty file when it is gone; null when it cannot be read
     * (a sandbox that is not running, a binary or too large file).
     *
     * @return list<string>|null
     */
    private function linesOf(Thread $thread, string $path): ?array
    {
        try {
            $file = $this->files->read($thread, FileScope::Repository, $path);
        } catch (NotFoundHttpException) {
            return [];
        } catch (Throwable) {
            return null;
        }

        if ($file->isBinary || $file->isTooLarge || $file->content === null) {
            return null;
        }

        return explode("\n", $file->content);
    }
}
