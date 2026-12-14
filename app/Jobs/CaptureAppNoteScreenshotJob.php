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
use App\Services\Threads\Preview\ThreadPreviewHosts;
use App\Services\Threads\ThreadShell;
use App\Services\Threads\ThreadTasks;
use App\Support\PreviewHost;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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

    /** How far above the element the picture starts, and the height of the browser's window in frame pixels. */
    private const int LEAD = 400;

    private const int VIEWPORT_HEIGHT = 900;

    /**
     * The largest picture the job reads. A real picture is at most 4000 x 900 (the widest frame a note accepts by the
     * window's height), 3.6M pixels. At the caps the job holds, at its peak, the pulled bytes (up to 8 MB), GD's decoded
     * image (4 bytes per pixel, 16 MB), the output buffer of the marked PNG and the string it returns (each about as
     * large as a noisy input): about 45 MB above what the worker held before, inside a queue worker's default 128 MB.
     * The sides and the bytes are checked before anything is read whole or decoded.
     */
    private const int MAX_PIXELS = 4_000_000;

    private const int MAX_SIDE = 8000;

    private const int MAX_BYTES = 8 * 1024 * 1024;

    private const int COMMAND_TIMEOUT_SECONDS = 30;

    /** The marker colour, `#2563eb`, and its thickness in pixels. */
    private const int MARKER_COLOUR = 0x2563EB;

    private const int MARKER_WIDTH = 3;

    public int $tries = 1;

    public int $timeout = 90;

    public function __construct(public int $noteId) {}

    public function handle(SandboxManager $sandboxes, ThreadPreviewDevServer $devServer, ThreadPreviewHosts $hosts): void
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
        $appName = $note->appAnchor()['app'];

        $app = null;

        // The ready port is the default app's; another app is reached on the port its manifest entry declares.
        if ($port !== null && $appName !== null) {
            $manifest = $devServer->cachedManifest($thread);
            $app = $manifest?->app($appName);
            $port = $manifest === null || $app === null ? null : $manifest->portFor($app);
        }
        $head = ThreadTasks::head($thread);
        $base = $hosts->hostnameFor($thread);
        $hostApp = $app === null || $app->isDefault ? null : $app->name;

        if ($port === null || $head === null || ! PreviewHost::appHostnameFits($base, $hostApp)) {
            return;
        }

        try {
            $png = $this->capture($sandboxes, $thread, $note, $port, PreviewHost::appHostname($base, $hostApp));

            if ($png === null) {
                return;
            }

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
     * The marked picture, as PNG bytes. The browser shows the page in a window of the person's frame width, scrolled to
     * just above the element, and the picture is of that window only, so its size does not grow with the page. The
     * scroll is instant, so a page with `scroll-behavior: smooth` is already in place when its position is read and the
     * picture is taken. The session and the remote file carry a random suffix so nothing else in the sandbox can guess
     * or plant the file. The remote file is removed and the browser session closed whenever a command ran, and the
     * local temp file is removed in every case. When the browser did not end on the note's page (a sign-in page, a
     * redirect) or the element is not on it, there is no picture: a marker on the wrong page is worse than none.
     *
     * @throws Throwable
     */
    private function capture(SandboxManager $sandboxes, Thread $thread, ThreadNote $note, int $port, string $host): ?string
    {
        $anchor = $note->appAnchor();
        $session = "yak-note-{$note->id}-" . Str::lower(Str::random(16));
        $remote = "/tmp/{$session}.png";
        $local = tempnam(sys_get_temp_dir(), 'yak-note');
        $scrollTarget = max(0, (int) floor($anchor['rect']['y']) - self::LEAD);

        try {
            foreach ([
                ['set', 'viewport', (string) $anchor['frameWidth'], (string) self::VIEWPORT_HEIGHT],
                ['open', "http://localhost:{$port}{$anchor['path']}", '--headers', json_encode(['Host' => $host], JSON_THROW_ON_ERROR)],
                ['wait', '1500'],
            ] as $arguments) {
                $this->run($sandboxes, $thread, ['yak-browser', '--session', $session, ...$arguments]);
            }

            $path = json_encode(explode('#', $anchor['path'])[0], JSON_UNESCAPED_SLASHES);
            $selector = json_encode($anchor['selector'], JSON_UNESCAPED_SLASHES);
            $script = "window.scrollTo({top: {$scrollTarget}, left: 0, behavior: \"instant\"}); (() => { try { return location.pathname + location.search === {$path} && document.querySelector({$selector}) ? Math.round(window.scrollY) : -1; } catch (error) { return -1; } })()";
            $scrolledTo = trim($this->run($sandboxes, $thread, ['yak-browser', '--session', $session, 'eval', $script])->output());

            if ($scrolledTo === '-1') {
                return null;
            }

            if (preg_match('/^\d{1,7}$/', $scrolledTo) !== 1) {
                throw new RuntimeException('The browser did not say where it scrolled to.');
            }

            $this->run($sandboxes, $thread, ['yak-browser', '--session', $session, 'screenshot', $remote]);
            ThreadShell::for($thread)->pullFile((string) $thread->sandbox_container, $remote, (string) $local);

            return $this->marked($this->readPicture((string) $local), $anchor['rect'], $anchor['frameWidth'], (int) $scrolledTo);
        } finally {
            @unlink((string) $local);

            foreach ([['rm', '-f', $remote], ['yak-browser', '--session', $session, 'close']] as $command) {
                try {
                    $sandboxes->exec($thread, $command, null, [], self::COMMAND_TIMEOUT_SECONDS);
                } catch (Throwable) {
                    // The file, the session or the sandbox is already gone; the picture's outcome does not depend on it.
                }
            }
        }
    }

    /**
     * The pulled bytes, once they are known to be a PNG small enough to decode: the size is read from the header,
     * which costs nothing, so a picture that would not fit the worker is refused before GD allocates it.
     */
    private function readPicture(string $local): string
    {
        $bytes = filesize($local);

        if ($bytes === false || $bytes > self::MAX_BYTES) {
            throw new RuntimeException('The browser wrote a picture that is too large.');
        }

        $png = (string) file_get_contents($local);
        $size = @getimagesizefromstring($png);

        if ($size === false || $size[2] !== IMAGETYPE_PNG) {
            throw new RuntimeException('The browser wrote something that is not a PNG.');
        }

        if ($size[0] < 1 || $size[1] < 1 || $size[0] > self::MAX_SIDE || $size[1] > self::MAX_SIDE || $size[0] * $size[1] > self::MAX_PIXELS) {
            throw new RuntimeException("The browser wrote a picture of {$size[0]} x {$size[1]} pixels, more than the job decodes.");
        }

        return $png;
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
     * Draws a 3 pixel marker around the element's rectangle. The rectangle is in page pixels of the person's frame, so
     * it is moved up by how far the browser scrolled, and scaled when the browser wrote a wider picture.
     *
     * @param  array{x: float|int, y: float|int, width: float|int, height: float|int}  $rect
     */
    private function marked(string $png, array $rect, int $frameWidth, int $scrolledTo): string
    {
        $image = imagecreatefromstring($png);

        if ($image === false) {
            throw new RuntimeException('The browser wrote a picture that cannot be read.');
        }

        $scale = imagesx($image) / max(1, $frameWidth);
        $left = (int) round($rect['x'] * $scale);
        $top = (int) round(($rect['y'] - $scrolledTo) * $scale);
        $right = (int) round(($rect['x'] + $rect['width']) * $scale);
        $bottom = (int) round(($rect['y'] + $rect['height'] - $scrolledTo) * $scale);

        for ($offset = 1; $offset <= self::MARKER_WIDTH; $offset++) {
            imagerectangle($image, $left - $offset, $top - $offset, $right + $offset, $bottom + $offset, self::MARKER_COLOUR);
        }

        ob_start();
        imagepng($image);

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
