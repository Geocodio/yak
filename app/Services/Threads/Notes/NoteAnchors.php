<?php

namespace App\Services\Threads\Notes;

use App\Enums\FileScope;
use App\Enums\NoteState;
use App\Enums\NoteSurface;
use App\Models\Artifact;
use App\Models\Thread;
use App\Models\ThreadNote;
use App\Services\SharedFiles\MarkdownDocument;
use App\Services\SharedFiles\ParsedSharedFile;
use App\Services\SharedFiles\SharedFileIds;
use App\Services\Threads\Files\SandboxFiles;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Storage;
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

    /** How many elements of one tag are tried when an element is looked for by its text. */
    private const int MAX_TEXT_SEARCH_ELEMENTS = 2000;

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
     * The anchor of a note on a shared file, pointed at the same element in a newer version of the file: found by its
     * id (the text must still start the same way), then by its selector, then as the first element of its tag whose
     * text starts with the anchor's text. Null when the element is gone, or when the file is over the caps of
     * `SharedFileIds::parse`. The element's path is taken from the new version, and its id is kept as `claudeYakId`
     * only when Claude's own file (`$claudesFile`) carries it.
     *
     * @param  array{artifactId: string, fileName: string, version: int, yakId: ?string, selector: string, tag: string, text: string, elementPath: ?string, claudeYakId: ?string}  $anchor
     * @return array{artifactId: string, fileName: string, version: int, yakId: ?string, selector: string, tag: string, text: string, elementPath: ?string, claudeYakId: ?string}|null
     */
    public static function relocateSharedFile(array $anchor, string|ParsedSharedFile $html, ?string $claudesFile = null): ?array
    {
        if (is_string($html)) {
            return SharedFileIds::withParseMemory(function () use ($anchor, $html, $claudesFile): ?array {
                $file = SharedFileIds::parse($html);

                return $file === null ? null : self::relocateSharedFile($anchor, $file, $claudesFile);
            });
        }

        $file = $html;

        $document = $file->document;
        $textStillMatches = fn (Element $element): bool => $anchor['text'] === '' || str_starts_with($file->textOf($element), $anchor['text']);
        $found = null;

        if ($anchor['yakId'] !== null && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $anchor['yakId']) === 1) {
            $found = self::firstMatch($document, '[data-yak-id="' . $anchor['yakId'] . '"]');
        }

        if ($found === null || ! $textStillMatches($found)) {
            $found = self::firstMatch($document, $anchor['selector']);
        }

        if ($found === null || ! $textStillMatches($found)) {
            $found = null;

            if ($anchor['text'] !== '') {
                foreach ($document->getElementsByTagName($anchor['tag']) as $index => $candidate) {
                    if ($index >= self::MAX_TEXT_SEARCH_ELEMENTS) {
                        break;
                    }

                    if ($textStillMatches($candidate)) {
                        $found = $candidate;

                        break;
                    }
                }
            }
        }

        if ($found === null) {
            return null;
        }

        $yakId = $found->getAttribute('data-yak-id');

        return [
            ...$anchor,
            'yakId' => $yakId,
            'selector' => $yakId === null ? $anchor['selector'] : '[data-yak-id="' . $yakId . '"]',
            'elementPath' => SharedFileIds::pathOf($found),
            'claudeYakId' => $yakId !== null && $claudesFile !== null && SharedFileIds::hasId($claudesFile, $yakId) ? $yakId : null,
        ];
    }

    private static function firstMatch(HTMLDocument $document, string $selector): ?Element
    {
        try {
            return $document->querySelector($selector);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Moves the ready notes on shared files to the newest version of their file, or outdates the ones whose element is
     * gone. A sent or done note keeps the version Claude read. A thread that never had a note costs no query. A kept
     * copy that is the file's own bytes is one the bounded id pass of `SharedFileIds::addToFile` refused or skipped, so it
     * is never parsed in this process, and its file's ready notes stay on the version they were pinned on. The kept copy
     * of a Markdown file is its Markdown, which is rendered into the page the notes were pinned on before it is parsed.
     */
    public function refreshSharedFiles(Thread $thread): void
    {
        if ($thread->last_note_number === 0) {
            return;
        }

        $notes = ThreadNote::query()
            ->where('thread_id', $thread->id)
            ->where('state', NoteState::Ready)
            ->where('surface', NoteSurface::SharedFile)
            ->get();

        if ($notes->isEmpty()) {
            return;
        }

        $files = Artifact::query()
            ->shared()
            ->whereIn('public_id', $notes->map(fn (ThreadNote $note): string => $note->sharedFileAnchor()['artifactId'])->unique()->all())
            ->with('versions')
            ->get()
            ->keyBy('public_id');
        $hasChanged = false;

        foreach ($notes->groupBy(fn (ThreadNote $note): string => $note->sharedFileAnchor()['artifactId']) as $publicId => $notesOfFile) {
            $file = $files->get($publicId);

            if ($file === null || ! $file->hasKeptVersion($file->currentVersion())) {
                continue;
            }

            $current = $file->currentVersion();
            $disk = Storage::disk('artifacts');
            $keptPath = $file->versionPath($current);

            $isMarkdown = MarkdownDocument::isMarkdown((string) $file->filename);

            if (! $disk->exists($keptPath) || ! $disk->exists((string) $file->disk_path) || $disk->size((string) $file->disk_path) > SharedFileIds::MAX_BYTES || (! $isMarkdown && md5_file($disk->path($keptPath)) === $file->content_hash)) {
                continue;
            }

            SharedFileIds::withParseMemory(function () use ($keptPath, $disk, $file, $notesOfFile, $current, $isMarkdown, &$hasChanged): void {
                $html = $disk->get($keptPath);
                $html = $isMarkdown && is_string($html) ? MarkdownDocument::render($html, (string) $file->filename) : $html;
                $parsed = is_string($html) ? SharedFileIds::parse($html) : null;
                unset($html);

                if ($parsed === null) {
                    return;
                }

                $claudesFile = $disk->get((string) $file->disk_path);

                foreach ($notesOfFile as $note) {
                    $anchor = $note->sharedFileAnchor();

                    if ($anchor['version'] >= $current) {
                        continue;
                    }

                    $moved = self::relocateSharedFile($anchor, $parsed, is_string($claudesFile) ? $claudesFile : null);
                    $changes = $moved === null
                        ? ['state' => NoteState::Outdated]
                        : ['anchor' => json_encode([...$moved, 'version' => $current], JSON_THROW_ON_ERROR)];

                    $hasChanged = ThreadNote::query()->whereKey($note->id)->where('state', NoteState::Ready)->update($changes) > 0 || $hasChanged;
                }
            });
        }

        if ($hasChanged) {
            $this->notes->publishChange($thread->id);
        }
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
            NoteSurface::SharedFile, NoteSurface::App, NoteSurface::ApiResponse => $note->anchor,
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
