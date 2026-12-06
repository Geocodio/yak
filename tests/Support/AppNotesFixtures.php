<?php

use App\Enums\ThreadSandboxState;
use App\Jobs\CaptureAppNoteScreenshotJob;
use App\Models\Thread;
use App\Models\ThreadNote;
use App\Models\User;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\Preview\ThreadPreviewHosts;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadShell;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/../Feature/Threads/Notes/NoteTestHelpers.php';

/**
 * The app fixture's HTML. `app` carries the notes script tag the way the preview proxy writes it, `strict` leaves it out
 * (an app that allows scripts only by nonce), and `strict` with `$lateSeconds` adds the script after that wait.
 * `data-yak-parent` names the dashboard's origin: the address the test browser reaches the server on.
 */
function appNotesFixtureHtml(Request $request, string $variant, float $lateSeconds = 0, ?string $parent = null): string
{
    $parent ??= 'http://127.0.0.1:' . $request->getPort();
    $tag = '<script src="/yak-notes.js" nonce="yaknotes" data-yak-parent="' . e($parent) . '" defer></script>';

    $notesScript = match (true) {
        $variant === 'strict' && $lateSeconds > 0 => '<script>setTimeout(function () { var tag = document.createElement("script"); tag.src = "/yak-notes.js"; tag.setAttribute("data-yak-parent", ' . json_encode($parent) . '); document.head.appendChild(tag); }, ' . (int) ($lateSeconds * 1000) . ');</script>',
        $variant === 'strict' => '',
        default => $tag,
    };

    return str_replace('__NOTES_SCRIPT__', $notesScript, (string) file_get_contents(base_path('tests/Fixtures/app-notes/app.html')));
}

/**
 * Registers `/test/app-notes/{page}` on the dashboard's own host (the page loaded straight into the browser, as the
 * script tests do), and the same fixture at `/` and `/contacts/northwind` on the host `localhost`, which the browser
 * treats as another origin than `127.0.0.1`: where the Preview tab frames the running app.
 * `?parent=<origin>` overrides `data-yak-parent` on the first route.
 */
function registerAppNotesFixtureRoutes(string $variant = 'app', float $lateSeconds = 0): void
{
    Route::get('/test/app-notes/{page}', fn (Request $request, string $page) => response(appNotesFixtureHtml($request, $page, 0, $request->query('parent') === null ? null : (string) $request->query('parent')))->header('Content-Type', 'text/html; charset=utf-8'));

    // A page that is not the preview posts a pick to whatever frames it, as a hostile page would.
    Route::get('/test/app-notes-forge', fn () => response('<!doctype html><script>window.parent.postMessage({ type: "yak.notes.pick", anchor: { id: null, selector: "body", tag: "body", text: "forged" }, rect: { x: 0, y: 0, width: 10, height: 10 } }, "*");</script>')->header('Content-Type', 'text/html; charset=utf-8'));

    foreach (['/', '/contacts/northwind'] as $path) {
        Route::domain('localhost')->get($path, fn (Request $request) => response(appNotesFixtureHtml($request, $variant, $lateSeconds))->header('Content-Type', 'text/html; charset=utf-8'));
    }
}

/**
 * Makes every thread's preview address `http://localhost:<the test server's port>/`: another origin than the dashboard,
 * the way the preview hosts are.
 */
function previewOnLocalhost(): void
{
    app()->bind(ThreadPreviewHosts::class, fn (): ThreadPreviewHosts => new class extends ThreadPreviewHosts
    {
        public function hostnameFor(Thread $thread): string
        {
            return 'localhost:' . request()->getPort();
        }

        public function urlFor(Thread $thread, string $path = '/'): string
        {
            return 'http://' . $this->hostnameFor($thread) . '/' . ltrim($path, '/');
        }
    });
}

/**
 * Gives a thread a running sandbox and a ready preview on the app fixture, with notes on the running app on.
 */
function enableAppPreview(Thread $thread, string $variant = 'app', float $lateSeconds = 0): Thread
{
    registerAppNotesFixtureRoutes($variant, $lateSeconds);
    previewOnLocalhost();
    Bus::fake([CaptureAppNoteScreenshotJob::class]);
    config(['yak.threads.app_notes' => true]);
    $thread->forceFill(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-test'])->save();
    // The page's heartbeat and Files tell the sandbox's idle timer.
    app(ThreadSandbox::class)->shouldReceive('touch', 'markSessionOpen')->byDefault();
    Cache::put("thread-preview:state:{$thread->id}", 'ready');

    return $thread->refresh();
}

/**
 * Priya's team thread with its preview ready on the app fixture, notes on the running app on.
 *
 * @return array{0: Thread, 1: User, 2: User}
 */
function appNotesPreviewWorld(string $variant = 'app', float $lateSeconds = 0): array
{
    [$thread, $priya] = notesWorldWithRunner();
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);

    return [enableAppPreview($thread, $variant, $lateSeconds), $priya, $jonas];
}

/**
 * Takes the note's picture the way the queued job does, with the sandbox's browser and the pull faked.
 */
function runAppNoteScreenshot(Thread $thread, ThreadNote $note): void
{
    Storage::fake('artifacts');
    Cache::put("thread-preview:ready:{$thread->id}", ['port' => 5173, 'at' => now()->getTimestamp()], 60);
    app()->instance(SandboxManager::class, new FakeSandboxManager);
    $shell = noteFakeShell(fn (): string => notePagePng());
    app()->bind(ThreadShell::class, fn () => $shell);

    app()->call([new CaptureAppNoteScreenshotJob($note->id), 'handle']);
}
