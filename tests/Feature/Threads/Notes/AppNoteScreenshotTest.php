<?php

use App\Contracts\SandboxShell;
use App\DataTransferObjects\PreviewManifest;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadVisibility;
use App\Events\ThreadEventBroadcast;
use App\Exceptions\SandboxCommandFailed;
use App\Http\Resources\TaskDetailData;
use App\Http\Resources\ThreadComposerData;
use App\Http\Resources\ThreadMessagesData;
use App\Http\Resources\ThreadNotesData;
use App\Jobs\CaptureAppNoteScreenshotJob;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\ThreadNote;
use App\Models\User;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use App\Services\Threads\Preview\ThreadPreviewHosts;
use App\Services\Threads\ThreadDeleter;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadShell;
use App\Support\AttachmentNumbering;
use App\Support\PreviewHost;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/NoteTestHelpers.php';

/**
 * A thread with a running sandbox, a dev server that answered on port 5173 and one app note, with the browser and the
 * pull faked. The job has not run yet.
 *
 * @param  array<string, mixed>  $anchor  replaces keys of the note's anchor
 * @return array{0: Thread, 1: User, 2: ThreadNote, 3: FakeSandboxManager, 4: SandboxShell}
 */
function noteCaptureWorld(?Closure $onPull = null, array $anchor = [], int $scrolledTo = 0): array
{
    Storage::fake('artifacts');
    [$thread, $priya] = appNotesWorld();
    Cache::put("thread-preview:ready:{$thread->id}", ['port' => 5173, 'at' => now()->getTimestamp()], 60);
    $note = ThreadNote::factory()->create([
        'thread_id' => $thread->id,
        'author_user_id' => $priya->id,
        'body' => 'Show who logged each call.',
        'surface' => 'app',
        'anchor' => appNotePayload(['anchor' => $anchor])['anchor'] + ['screenshotAttachmentId' => null],
    ]);
    $thread->forceFill(['last_note_number' => 1])->save();

    $sandboxes = noteFakeSandboxes($scrolledTo);
    app()->instance(SandboxManager::class, $sandboxes);
    $shell = noteFakeShell($onPull ?? fn (): string => notePagePng());
    app()->bind(ThreadShell::class, fn () => $shell);

    return [$thread->refresh(), $priya, $note, $sandboxes, $shell];
}

function runNoteCapture(ThreadNote $note): void
{
    app()->call([new CaptureAppNoteScreenshotJob($note->id), 'handle']);
}

/**
 * @return list<string> the commands the job ran in the sandbox, as one line each, with the session's random suffix
 *                      written as `{session}`
 */
function sandboxCommandsOf(FakeSandboxManager $sandboxes): array
{
    return array_values(array_map(fn (array $call): string => (string) preg_replace('/yak-note-\d+-[a-z0-9]{16}/', '{session}', implode(' ', $call['arguments']['command'])), array_filter($sandboxes->calls, fn (array $call): bool => $call['operation'] === 'exec')));
}

/** A white one-bit PNG: a huge picture that is a tiny file and costs no memory to make. */
function noteOneBitPng(int $width, int $height): string
{
    $chunk = fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));

    return "\x89PNG\r\n\x1a\n"
        . $chunk('IHDR', pack('NNCCCCC', $width, $height, 1, 0, 0, 0, 0))
        . $chunk('IDAT', (string) gzcompress(str_repeat("\0" . str_repeat("\xff", intdiv($width + 7, 8)), $height), 1))
        . $chunk('IEND', '');
}

/** The picture of one stored attachment, decoded. */
function noteStoredImage(): GdImage
{
    return imagecreatefromstring((string) Storage::disk('artifacts')->get(TaskAttachment::query()->sole()->disk_path));
}

it('stores a marked picture of the page and links it to the note', function () {
    [$thread, , $note, $sandboxes, $shell] = noteCaptureWorld();
    Event::fake([ThreadEventBroadcast::class]);

    runNoteCapture($note);

    $attachment = TaskAttachment::query()->sole();
    $image = noteStoredImage();
    $host = app(ThreadPreviewHosts::class)->hostnameFor($thread);
    $session = str(implode(' ', $sandboxes->calls[0]['arguments']['command']))->after('--session ')->before(' ')->toString();

    expect(sandboxCommandsOf($sandboxes))->toBe([
        'yak-browser --session {session} set viewport 1280 900',
        'yak-browser --session {session} open http://localhost:5173/contacts/northwind --headers {"Host":"' . $host . '"}',
        'yak-browser --session {session} wait 1500',
        'yak-browser --session {session} eval window.scrollTo({top: 0, left: 0, behavior: "instant"}); (() => { try { return location.pathname + location.search === "/contacts/northwind" && document.querySelector("body > main:nth-of-type(1) > ul:nth-of-type(1) > li:nth-of-type(2)") ? Math.round(window.scrollY) : -1; } catch (error) { return -1; } })()',
        'yak-browser --session {session} screenshot /tmp/{session}.png',
        'rm -f /tmp/{session}.png',
        'yak-browser --session {session} close',
    ])
        ->and($session)->toMatch('/^yak-note-' . $note->id . '-[a-z0-9]{16}$/')
        ->and($shell->pulled)->toBe(["/tmp/{$session}.png"])
        ->and($attachment->context)->toBe(TaskAttachment::CONTEXT_NOTE_SCREENSHOT)
        ->and($attachment->mime_type)->toBe('image/png')
        ->and($attachment->original_name)->toBe('note-1.png')
        ->and($attachment->yak_task_id)->toBe($thread->headTask()->id)
        ->and(imagesx($image))->toBeLessThanOrEqual(1280)
        ->and(imagesy($image))->toBe(900)
        ->and(imagecolorat($image, 39, 330))->toBe(0x2563EB)
        ->and(imagecolorat($image, 51, 344))->toBe(0xFFFFFF)
        ->and($note->refresh()->appAnchor()['screenshotAttachmentId'])->toBe($attachment->id);
    Event::assertDispatchedTimes(ThreadEventBroadcast::class, 1);
    Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $broadcast): bool => $broadcast->type === 'notes.changed');
});

it('marks the element where the page stopped scrolling', function (int $scrolledTo, int $markedAt) {
    [, , $note, $sandboxes] = noteCaptureWorld(anchor: ['rect' => ['x' => 100, 'y' => 1500, 'width' => 200, 'height' => 40]], scrolledTo: $scrolledTo);

    runNoteCapture($note);

    $image = noteStoredImage();

    expect(sandboxCommandsOf($sandboxes)[3])->toContain('window.scrollTo({top: 1100, ')
        ->and(imagecolorat($image, 98, $markedAt + 10))->toBe(0x2563EB)
        ->and(imagecolorat($image, 98, ($markedAt === 400 ? 500 : 400) + 10))->toBe(0xFFFFFF);
})->with([
    'at 400 pixels above it' => [1100, 400],
    'at the end of the page' => [1000, 500],
]);

it('asks the browser for the stored path, query and selector on the port and host of the noted app', function (?string $app, int $port) {
    [$thread, , $note, $sandboxes] = noteCaptureWorld(anchor: ['path' => '/a/b?x=1&y=2#top', 'selector' => 'main > p:nth-of-type(1)'] + ($app === null ? [] : ['app' => $app]));
    app(ThreadPreviewDevServer::class)->cacheManifest($thread, PreviewManifest::fromArray([
        'port' => 5173,
        'apps' => [['name' => 'web', 'default' => true], ['name' => 'api', 'port' => 4000]],
    ]));

    runNoteCapture($note);

    $base = app(ThreadPreviewHosts::class)->hostnameFor($thread);
    $host = $app === 'api' ? PreviewHost::appHostname($base, 'api') : $base;

    expect(sandboxCommandsOf($sandboxes)[1])->toBe("yak-browser --session {session} open http://localhost:{$port}/a/b?x=1&y=2#top --headers {\"Host\":\"{$host}\"}")
        ->and(sandboxCommandsOf($sandboxes)[3])->toContain('location.pathname + location.search === "/a/b?x=1&y=2"')
        ->toContain('document.querySelector("main > p:nth-of-type(1)")');
})->with([
    'no app named' => [null, 5173],
    'the default app' => ['web', 5173],
    'another app' => ['api', 4000],
]);

it('takes no picture when the browser did not end on the page of the note or the element is not there', function () {
    [, , $note, $sandboxes, $shell] = noteCaptureWorld(scrolledTo: -1);
    Exceptions::fake();

    runNoteCapture($note);

    Exceptions::assertNothingReported();
    expect($shell->pulled)->toBe([])
        ->and(TaskAttachment::query()->count())->toBe(0)
        ->and(Storage::disk('artifacts')->allFiles())->toBe([])
        ->and($note->refresh()->appAnchor()['screenshotAttachmentId'])->toBeNull()
        ->and(array_slice(sandboxCommandsOf($sandboxes), -2))->toBe(['rm -f /tmp/{session}.png', 'yak-browser --session {session} close']);
});

it('runs no command without a running sandbox, a ready app, an open thread or a note still waiting for its picture', function (Closure $change) {
    [$thread, , $note, $sandboxes] = noteCaptureWorld();
    $change($thread, $note);

    runNoteCapture($note);

    expect($sandboxes->calls)->toBe([])
        ->and(TaskAttachment::query()->count())->toBe(0);
})->with([
    'paused sandbox' => [fn (Thread $thread) => $thread->forceFill(['sandbox_state' => ThreadSandboxState::Paused])->save()],
    'no ready port' => [fn (Thread $thread) => Cache::forget("thread-preview:ready:{$thread->id}")],
    'app missing from the manifest' => [fn (Thread $thread, ThreadNote $note) => $note->forceFill(['anchor' => ['app' => 'gone'] + $note->anchor])->save()],
    'note removed' => [fn (Thread $thread, ThreadNote $note) => $note->delete()],
    'note already pictured' => [fn (Thread $thread, ThreadNote $note) => $note->forceFill(['anchor' => ['screenshotAttachmentId' => 999] + $note->anchor])->save()],
    'closed thread' => [fn (Thread $thread) => $thread->forceFill(['status' => 'closed'])->save()],
]);

it('keeps the note without a picture when the browser fails or writes something the job must not decode', function (string $failure) {
    $picture = fn (): string => match ($failure) {
        'pull refused' => throw new RuntimeException('Refusing to pull: too big.'),
        'not a picture' => 'not a png',
        'a JPEG' => (function (): string {
            ob_start();
            imagejpeg(imagecreatetruecolor(1280, 900));

            return (string) ob_get_clean();
        })(),
        'too many pixels' => noteOneBitPng(4001, 1000),
        'a side too long' => noteOneBitPng(8001, 1),
        'too many bytes' => str_pad(notePagePng(), 8 * 1024 * 1024 + 1, "\0"),
        default => notePagePng(),
    };
    $local = null;
    [, , $note, $sandboxes] = noteCaptureWorld(function (string $path) use (&$local, $picture): string {
        $local = $path;

        return $picture();
    });
    $empty = fn (int $count) => array_map(fn () => $sandboxes->queueExecResult(Process::result()), range(1, $count));

    if ($failure === 'screenshot command') {
        $empty(4);
        $sandboxes->queueExecResult(Process::result(errorOutput: 'no browser', exitCode: 1));
    }

    if ($failure === 'scroll answer') {
        $empty(3);
        $sandboxes->queueExecResult(Process::result('undefined'));
    }

    if ($failure === 'sandbox gone') {
        $empty(1);
        $sandboxes->queueExecResult(SandboxCommandFailed::for('exec', Process::result(errorOutput: 'gone', exitCode: 1)));
    }

    runNoteCapture($note);

    expect($note->refresh()->appAnchor()['screenshotAttachmentId'])->toBeNull()
        ->and($note->body)->toBe('Show who logged each call.')
        ->and(TaskAttachment::query()->count())->toBe(0)
        ->and(Storage::disk('artifacts')->allFiles())->toBe([])
        ->and($local !== null && file_exists($local))->toBeFalse()
        ->and(array_slice(sandboxCommandsOf($sandboxes), -2))->toBe(['rm -f /tmp/{session}.png', 'yak-browser --session {session} close']);
})->with(['screenshot command', 'sandbox gone', 'scroll answer', 'pull refused', 'not a picture', 'a JPEG', 'too many pixels', 'a side too long', 'too many bytes']);

it('refuses a small file of a very tall page before decoding it', function () {
    $tallPage = noteOneBitPng(1280, 30000);
    [, , $note] = noteCaptureWorld(fn (): string => $tallPage);
    memory_reset_peak_usage();
    $before = memory_get_usage();

    runNoteCapture($note);

    expect(memory_get_peak_usage() - $before)->toBeLessThan(16 * 1024 * 1024)
        ->and(TaskAttachment::query()->count())->toBe(0);
});

it('takes the largest picture it accepts well inside a queue worker\'s memory', function () {
    $largest = str_pad(notePagePng(4000, 1000), 8 * 1024 * 1024, "\0");
    [, , $note] = noteCaptureWorld(fn (): string => $largest, ['frameWidth' => 4000]);
    memory_reset_peak_usage();
    $before = memory_get_usage();

    runNoteCapture($note);

    expect(memory_get_peak_usage() - $before)->toBeLessThan(64 * 1024 * 1024)
        ->and($note->refresh()->appAnchor()['screenshotAttachmentId'])->toBe(TaskAttachment::query()->sole()->id);
});

it('drops the picture of a note removed meanwhile', function () {
    [, , $note] = noteCaptureWorld();
    $shell = noteFakeShell(function () use ($note): string {
        $note->delete();

        return notePagePng();
    });
    app()->bind(ThreadShell::class, fn () => $shell);

    runNoteCapture($note);

    expect(ThreadNote::query()->count())->toBe(0)
        ->and(TaskAttachment::query()->count())->toBe(0)
        ->and(Storage::disk('artifacts')->allFiles())->toBe([]);
});

it('keeps the picture out of attachments, shows it only to people who see the thread and deletes it with the thread', function () {
    [$thread, $priya, $note] = noteCaptureWorld();
    $thread->forceFill(['visibility' => ThreadVisibility::Private])->save();
    runNoteCapture($note);
    $path = TaskAttachment::query()->sole()->disk_path;
    $thread->refresh();

    expect(AttachmentNumbering::nextNumberFor($thread->tasks()->get()))->toBe(1)
        ->and(ThreadComposerData::for($thread, $priya)['nextAttachmentNumber'])->toBe(1)
        ->and(json_encode(ThreadMessagesData::for($thread, $priya)))->not->toContain('note-1.png')
        ->and(json_encode(TaskDetailData::build($thread->headTask(), request())))->not->toContain('note-1.png')
        ->and($thread->headTask()->attachments()->count())->toBe(0)
        ->and(Storage::disk('artifacts')->exists($path))->toBeTrue();

    $url = ThreadNotesData::for($thread, $priya)['notes'][0]['anchor']['screenshotUrl'];
    $this->actingAs($priya)->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
    $this->actingAs(User::factory()->create())->get($url)->assertNotFound();

    $this->actingAs($priya)->mock(ThreadSandbox::class)->shouldReceive('destroy');
    $thread->forceFill(['sandbox_state' => ThreadSandboxState::None])->save();
    app(ThreadDeleter::class)->delete($thread);

    expect(TaskAttachment::query()->count())->toBe(0)
        ->and(Storage::disk('artifacts')->exists($path))->toBeFalse();
});
