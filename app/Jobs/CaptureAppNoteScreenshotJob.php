<?php

namespace App\Jobs;

use App\Enums\NoteSurface;
use App\Enums\ThreadSandboxState;
use App\Exceptions\SandboxCommandFailed;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\ThreadNote;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Notes\ThreadNotes;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use App\Services\Threads\ThreadShell;
use App\Services\Threads\ThreadTasks;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Takes a picture of the page a note on the running app was pinned on, with the sandbox's own browser (`yak-browser`),
 * so the untrusted app never runs inside Yak's container. The picture is a bonus: whatever goes wrong, the note stays as
 * it was saved and the job ends normally. It never wakes a sandbox.
 */
class CaptureAppNoteScreenshotJob implements ShouldQueue
{
    use Queueable;

    /** The longest part of the page a picture keeps, and how far above the element it starts. */
    private const int MAX_HEIGHT = 1600;

    private const int LEAD = 400;

    private const int COMMAND_TIMEOUT_SECONDS = 30;

    /** The marker colour, `#2563eb`, and its thickness in pixels. */
    private const int MARKER_COLOUR = 0x2563EB;

    private const int MARKER_WIDTH = 3;

    public int $tries = 1;

    public int $timeout = 90;

    public function __construct(public int $noteId) {}

    public function handle(SandboxManager $sandboxes, ThreadPreviewDevServer $devServer): void
    {
        $note = ThreadNote::query()->find($this->noteId);

        if ($note === null || $note->surface !== NoteSurface::App || $note->appAnchor()['screenshotAttachmentId'] !== null) {
            return;
        }

        $thread = Thread::query()->withoutGlobalScopes()->find($note->thread_id);

        if ($thread === null || ! $thread->isOpen() || $thread->sandbox_state !== ThreadSandboxState::Running) {
            return;
        }

        $port = $devServer->readyPort($thread);
        $head = ThreadTasks::head($thread);

        if ($port === null || $head === null) {
            return;
        }

        try {
            $png = $this->capture($sandboxes, $thread, $note, $port);
            $attachment = TaskAttachment::storeContent("note-{$note->number}.png", $png, 'image/png', [
                'yak_task_id' => $head->id,
                'context' => TaskAttachment::CONTEXT_NOTE_SCREENSHOT,
            ]);
            $this->attach($note, $attachment);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * The marked picture, as PNG bytes. The browser session is closed whenever a command ran, and the local temp file
     * is removed in every case.
     *
     * @throws Throwable
     */
    private function capture(SandboxManager $sandboxes, Thread $thread, ThreadNote $note, int $port): string
    {
        $anchor = $note->appAnchor();
        $session = "yak-note-{$note->id}";
        $remote = "/tmp/{$session}.png";
        $local = tempnam(sys_get_temp_dir(), 'yak-note');

        try {
            foreach ([
                ['set', 'viewport', (string) $anchor['frameWidth'], '900'],
                ['open', "http://localhost:{$port}{$anchor['path']}"],
                ['wait', '1500'],
                ['screenshot', '--full', $remote],
            ] as $arguments) {
                $this->run($sandboxes, $thread, ['yak-browser', '--session', $session, ...$arguments]);
            }

            ThreadShell::for($thread)->pullFile((string) $thread->sandbox_container, $remote, (string) $local);
            $sandboxes->exec($thread, ['rm', '-f', $remote], null, [], self::COMMAND_TIMEOUT_SECONDS);

            return $this->marked((string) file_get_contents((string) $local), $anchor['rect'], $anchor['frameWidth']);
        } finally {
            @unlink((string) $local);

            try {
                $sandboxes->exec($thread, ['yak-browser', '--session', $session, 'close'], null, [], self::COMMAND_TIMEOUT_SECONDS);
            } catch (Throwable) {
                // The session is already gone or the sandbox is; the picture's outcome does not depend on it.
            }
        }
    }

    /**
     * @param  list<string>  $command
     *
     * @throws SandboxCommandFailed
     */
    private function run(SandboxManager $sandboxes, Thread $thread, array $command): ProcessResult
    {
        $result = $sandboxes->exec($thread, $command, null, [], self::COMMAND_TIMEOUT_SECONDS);

        if ($result->failed()) {
            throw SandboxCommandFailed::for(implode(' ', array_slice($command, 0, 4)), $result);
        }

        return $result;
    }

    /**
     * Crops to at most 1600 pixels starting 400 above the element and draws a 3 pixel marker around its rectangle.
     * The rectangle is in frame pixels, so it is scaled when the browser wrote a wider picture.
     *
     * @param  array{x: float|int, y: float|int, width: float|int, height: float|int}  $rect
     */
    private function marked(string $png, array $rect, int $frameWidth): string
    {
        $source = imagecreatefromstring($png);

        if ($source === false) {
            throw new RuntimeException('The browser wrote a picture that cannot be read.');
        }

        $scale = imagesx($source) / max(1, $frameWidth);
        $left = (int) round($rect['x'] * $scale);
        $top = (int) round($rect['y'] * $scale);
        $right = (int) round(($rect['x'] + $rect['width']) * $scale);
        $bottom = (int) round(($rect['y'] + $rect['height']) * $scale);

        $cropTop = min(max(0, $top - self::LEAD), max(0, imagesy($source) - 1));
        $cropped = imagecrop($source, ['x' => 0, 'y' => $cropTop, 'width' => imagesx($source), 'height' => min(self::MAX_HEIGHT, imagesy($source) - $cropTop)]);

        if ($cropped === false) {
            throw new RuntimeException('The picture could not be cropped.');
        }

        for ($offset = 1; $offset <= self::MARKER_WIDTH; $offset++) {
            imagerectangle($cropped, $left - $offset, $top - $cropTop - $offset, $right + $offset, $bottom - $cropTop + $offset, self::MARKER_COLOUR);
        }

        ob_start();
        imagepng($cropped);

        return (string) ob_get_clean();
    }

    /**
     * Links the picture to the note while the note still exists and has no picture; otherwise the picture goes.
     */
    private function attach(ThreadNote $note, TaskAttachment $attachment): void
    {
        $isLinked = DB::transaction(function () use ($note, $attachment): bool {
            $locked = ThreadNote::query()->lockForUpdate()->find($note->id);

            if ($locked === null || $locked->appAnchor()['screenshotAttachmentId'] !== null) {
                return false;
            }

            $locked->forceFill(['anchor' => ['screenshotAttachmentId' => $attachment->id] + $locked->anchor])->save();

            return true;
        });

        if (! $isLinked) {
            $attachment->delete();

            return;
        }

        app(ThreadNotes::class)->publishChange($note->thread_id);
    }
}
