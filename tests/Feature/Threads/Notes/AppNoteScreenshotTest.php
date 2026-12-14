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
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/NoteTestHelpers.php';

/**
 * A thread with a running sandbox, a dev server that answered on port 5173 and one app note, with the browser and the
 * pull faked. The job has not run yet.
 *
 * @return array{0: Thread, 1: User, 2: ThreadNote, 3: FakeSandboxManager, 4: SandboxShell}
 */
function noteCaptureWorld(?Closure $onPull = null, array $notePayload = [], int $scrolledTo = 0): array
{
    Storage::fake('artifacts');
    Queue::fake([CaptureAppNoteScreenshotJob::class]);
    [$thread, $priya] = appNotesWorld();
    Cache::put("thread-preview:ready:{$thread->id}", ['port' => 5173, 'at' => now()->getTimestamp()], 60);
    postNote($thread, $priya, appNotePayload($notePayload))->assertCreated();

    $sandboxes = noteFakeSandboxes($scrolledTo);
    app()->instance(SandboxManager::class, $sandboxes);
    $shell = noteFakeShell($onPull ?? fn (): string => notePagePng());
    app()->bind(ThreadShell::class, fn () => $shell);

    return [$thread->refresh(), $priya, ThreadNote::query()->sole(), $sandboxes, $shell];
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

it('stores a marked picture of the page and links it to the note', function () {
    [$thread, , $note, $sandboxes, $shell] = noteCaptureWorld();
    Event::fake([ThreadEventBroadcast::class]);

    runNoteCapture($note);

    $attachment = TaskAttachment::query()->sole();
    $image = imagecreatefromstring((string) Storage::disk('artifacts')->get($attachment->disk_path));
    $x = (int) round(40.5);
    $y = 320;

    $host = app(ThreadPreviewHosts::class)->hostnameFor($thread);

    expect(sandboxCommandsOf($sandboxes))->toBe([
        'yak-browser --session {session} set viewport 1280 900',
        'yak-browser --session {session} open http://localhost:5173/contacts/northwind --headers {"Host":"' . $host . '"}',
        'yak-browser --session {session} wait 1500',
        'yak-browser --session {session} eval window.scrollTo({top: 0, left: 0, behavior: "instant"}); (() => { try { return location.pathname + location.search === "/contacts/northwind" && document.querySelector("body > main:nth-of-type(1) > ul:nth-of-type(1) > li:nth-of-type(2)") ? Math.round(window.scrollY) : -1; } catch (error) { return -1; } })()',
        'yak-browser --session {session} screenshot /tmp/{session}.png',
        'rm -f /tmp/{session}.png',
        'yak-browser --session {session} close',
    ])
        ->and($shell->pulled)->toHaveCount(1)
        ->and($attachment->context)->toBe(TaskAttachment::CONTEXT_NOTE_SCREENSHOT)
        ->and($attachment->mime_type)->toBe('image/png')
        ->and($attachment->original_name)->toBe('note-1.png')
        ->and($attachment->yak_task_id)->toBe($thread->headTask()->id)
        ->and(imagesx($image))->toBeLessThanOrEqual(1280)
        ->and(imagesy($image))->toBe(900)
        ->and(imagecolorat($image, $x - 2, $y + 10))->toBe(0x2563EB)
        ->and(imagecolorat($image, $x + 10, $y + 24))->toBe(0xFFFFFF)
        ->and($note->refresh()->appAnchor()['screenshotAttachmentId'])->toBe($attachment->id);
    Event::assertDispatchedTimes(ThreadEventBroadcast::class, 1);
    Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $broadcast): bool => $broadcast->type === 'notes.changed');
});

it('pictures the window scrolled to 400 pixels above the element of a long page', function () {
    [, , $note, $sandboxes] = noteCaptureWorld(notePayload: ['anchor' => ['rect' => ['x' => 100, 'y' => 1500, 'width' => 200, 'height' => 40]]], scrolledTo: 1100);

    runNoteCapture($note);

    $attachment = TaskAttachment::query()->sole();
    $image = imagecreatefromstring((string) Storage::disk('artifacts')->get($attachment->disk_path));

    expect(sandboxCommandsOf($sandboxes)[3])->toBe('yak-browser --session {session} eval window.scrollTo({top: 1100, left: 0, behavior: "instant"}); (() => { try { return location.pathname + location.search === "/contacts/northwind" && document.querySelector("body > main:nth-of-type(1) > ul:nth-of-type(1) > li:nth-of-type(2)") ? Math.round(window.scrollY) : -1; } catch (error) { return -1; } })()')
        ->and(imagesy($image))->toBe(900)
        ->and(imagecolorat($image, 98, 400 + 10))->toBe(0x2563EB);
});

it('marks the element where the page stopped scrolling', function () {
    [, , $note] = noteCaptureWorld(notePayload: ['anchor' => ['rect' => ['x' => 100, 'y' => 1500, 'width' => 200, 'height' => 40]]], scrolledTo: 1000);

    runNoteCapture($note);

    $image = imagecreatefromstring((string) Storage::disk('artifacts')->get(TaskAttachment::query()->sole()->disk_path));

    expect(imagecolorat($image, 98, 500 + 10))->toBe(0x2563EB)
        ->and(imagecolorat($image, 98, 400 + 10))->toBe(0xFFFFFF);
});

it('stores no picture when the browser did not end on the note\'s page or the element is not there', function () {
    [, , $note, $sandboxes, $shell] = noteCaptureWorld(scrolledTo: -1);
    Exceptions::fake();

    runNoteCapture($note);

    Exceptions::assertNothingReported();
    expect($shell->pulled)->toBe([])
        ->and(TaskAttachment::query()->count())->toBe(0)
        ->and(Storage::disk('artifacts')->allFiles())->toBe([])
        ->and($note->refresh()->appAnchor()['screenshotAttachmentId'])->toBeNull()
        ->and($note->body)->toBe('Show who logged each call.')
        ->and(array_slice(sandboxCommandsOf($sandboxes), -2))->toBe(['rm -f /tmp/{session}.png', 'yak-browser --session {session} close']);
});

it('asks the browser for the stored path with its query and for the stored selector', function () {
    [, , $note, $sandboxes] = noteCaptureWorld(notePayload: ['anchor' => ['path' => '/a/b?x=1&y=2', 'selector' => 'main > p:nth-of-type(1)']]);

    runNoteCapture($note);

    expect(sandboxCommandsOf($sandboxes)[3])->toContain('location.pathname + location.search === "/a/b?x=1&y=2"')
        ->and(sandboxCommandsOf($sandboxes)[3])->toContain('document.querySelector("main > p:nth-of-type(1)")');
});

it('builds the address from localhost and the stored path', function () {
    [, , $note, $sandboxes] = noteCaptureWorld(notePayload: ['anchor' => ['path' => '/a/b?x=1&y=2']]);

    runNoteCapture($note);

    $open = collect(sandboxCommandsOf($sandboxes))->first(fn (string $command): bool => str_contains($command, ' open '));

    expect($open)->toStartWith('yak-browser --session {session} open http://localhost:5173/a/b?x=1&y=2 --headers');
});

it('asks for a non-default app on its own port with the hostname of that app', function () {
    [$thread, , $note, $sandboxes] = noteCaptureWorld(notePayload: ['anchor' => ['app' => 'api']]);
    app(ThreadPreviewDevServer::class)->cacheManifest($thread, PreviewManifest::fromArray([
        'port' => 5173,
        'apps' => [['name' => 'web', 'default' => true], ['name' => 'api', 'port' => 4000]],
    ]));

    runNoteCapture($note);

    $open = collect(sandboxCommandsOf($sandboxes))->first(fn (string $command): bool => str_contains($command, ' open '));

    expect($open)->toBe('yak-browser --session {session} open http://localhost:4000/contacts/northwind --headers {"Host":"' . PreviewHost::appHostname(app(ThreadPreviewHosts::class)->hostnameFor($thread), 'api') . '"}');
});

it('asks for the default app with the base hostname', function () {
    [$thread, , $note, $sandboxes] = noteCaptureWorld(notePayload: ['anchor' => ['app' => 'web']]);
    app(ThreadPreviewDevServer::class)->cacheManifest($thread, PreviewManifest::fromArray([
        'port' => 5173,
        'apps' => [['name' => 'web', 'default' => true], ['name' => 'api', 'port' => 4000]],
    ]));

    runNoteCapture($note);

    $open = collect(sandboxCommandsOf($sandboxes))->first(fn (string $command): bool => str_contains($command, ' open '));

    expect($open)->toBe('yak-browser --session {session} open http://localhost:5173/contacts/northwind --headers {"Host":"' . app(ThreadPreviewHosts::class)->hostnameFor($thread) . '"}');
});

it('takes no picture of a sleeping sandbox or a dev server that is not ready', function (string $reason) {
    [$thread, , $note, $sandboxes] = noteCaptureWorld();

    if ($reason === 'paused') {
        $thread->forceFill(['sandbox_state' => ThreadSandboxState::Paused])->save();
    } else {
        Cache::forget("thread-preview:ready:{$thread->id}");
    }

    runNoteCapture($note);

    expect($sandboxes->calls)->toBe([])
        ->and(TaskAttachment::query()->count())->toBe(0)
        ->and($note->refresh()->appAnchor()['screenshotAttachmentId'])->toBeNull();
})->with(['paused', 'no ready port']);

it('does nothing for a note that is gone, already has a picture or sits in a closed thread', function (string $case) {
    [$thread, $priya, $note, $sandboxes] = noteCaptureWorld();

    match ($case) {
        'gone' => $this->actingAs($priya)->deleteJson(route('threads.notes.destroy', [$thread, $note]))->assertNoContent(),
        'has picture' => $note->forceFill(['anchor' => ['screenshotAttachmentId' => 999] + $note->anchor])->save(),
        'closed' => $thread->forceFill(['status' => 'closed'])->save(),
    };

    runNoteCapture($note);

    expect($sandboxes->calls)->toBe([])->and(TaskAttachment::query()->count())->toBe(0);
})->with(['gone', 'has picture', 'closed']);

it('keeps the note when the browser fails', function (string $failure) {
    $onPull = $failure === 'size' ? fn () => throw new RuntimeException('Refusing to pull: too big.') : ($failure === 'png' ? fn (): string => 'not a png' : fn (): string => notePagePng());
    [, , $note, $sandboxes] = noteCaptureWorld($onPull);

    if ($failure === 'screenshot') {
        $sandboxes->queueExecResult(Process::result());
        $sandboxes->queueExecResult(Process::result());
        $sandboxes->queueExecResult(Process::result());
        $sandboxes->queueExecResult(Process::result());
        $sandboxes->queueExecResult(Process::result(errorOutput: 'no browser', exitCode: 1));
    }

    if ($failure === 'scroll') {
        foreach (range(1, 3) as $command) {
            $sandboxes->queueExecResult(Process::result());
        }

        $sandboxes->queueExecResult(Process::result('undefined'));
    }

    if ($failure === 'exec') {
        $sandboxes->queueExecResult(Process::result());
        $sandboxes->queueExecResult(SandboxCommandFailed::for('exec', Process::result(errorOutput: 'gone', exitCode: 1)));
    }

    runNoteCapture($note);

    expect($note->refresh()->appAnchor()['screenshotAttachmentId'])->toBeNull()
        ->and($note->body)->toBe('Show who logged each call.')
        ->and(TaskAttachment::query()->count())->toBe(0)
        ->and(Storage::disk('artifacts')->allFiles())->toBe([])
        ->and(array_slice(sandboxCommandsOf($sandboxes), -2))->toBe(['rm -f /tmp/{session}.png', 'yak-browser --session {session} close']);
})->with(['screenshot', 'exec', 'size', 'png', 'scroll']);

it('drops the picture of a note removed meanwhile', function () {
    [$thread, $priya, $note] = noteCaptureWorld();
    $shell = noteFakeShell(function () use ($thread, $priya, $note): string {
        test()->actingAs($priya)->deleteJson(route('threads.notes.destroy', [$thread, $note]))->assertNoContent();

        return notePagePng();
    });
    app()->bind(ThreadShell::class, fn () => $shell);

    runNoteCapture($note);

    expect(ThreadNote::query()->count())->toBe(0)
        ->and(TaskAttachment::query()->count())->toBe(0)
        ->and(Storage::disk('artifacts')->allFiles())->toBe([]);
});

it('keeps note pictures out of message attachments', function () {
    [$thread, $priya, $note] = noteCaptureWorld();
    runNoteCapture($note);
    $attachment = TaskAttachment::query()->sole();
    $conversation = $thread->tasks()->get();

    $messages = ThreadMessagesData::for($thread->refresh(), $priya);
    $detail = TaskDetailData::build($thread->headTask(), request());

    expect(AttachmentNumbering::nextNumberFor($conversation))->toBe(1)
        ->and(ThreadComposerData::for($thread, $priya)['nextAttachmentNumber'])->toBe(1)
        ->and(json_encode($messages))->not->toContain('note-1.png')
        ->and(json_encode($detail))->not->toContain('note-1.png')
        ->and($thread->headTask()->attachments()->count())->toBe(0)
        ->and($attachment->context)->toBe(TaskAttachment::CONTEXT_NOTE_SCREENSHOT);
});

it('deletes the picture with the thread', function () {
    [$thread, , $note] = noteCaptureWorld();
    runNoteCapture($note);
    $path = TaskAttachment::query()->sole()->disk_path;
    expect(Storage::disk('artifacts')->exists($path))->toBeTrue();

    $this->mock(ThreadSandbox::class)->shouldReceive('destroy');
    $thread->forceFill(['sandbox_state' => ThreadSandboxState::None])->save();
    app(ThreadDeleter::class)->delete($thread);

    expect(TaskAttachment::query()->count())->toBe(0)->and(Storage::disk('artifacts')->exists($path))->toBeFalse();
});

it('refuses a small picture of a very tall page before decoding it', function () {
    $tallPage = notePagePng(1280, 30000);
    [, , $note, $sandboxes] = noteCaptureWorld(fn (): string => $tallPage);
    $temporaryFiles = glob(sys_get_temp_dir() . '/yak-note*');
    memory_reset_peak_usage();
    $before = memory_get_usage();

    runNoteCapture($note);

    expect(memory_get_peak_usage() - $before)->toBeLessThan(16 * 1024 * 1024)
        ->and($note->refresh()->appAnchor()['screenshotAttachmentId'])->toBeNull()
        ->and($note->body)->toBe('Show who logged each call.')
        ->and(TaskAttachment::query()->count())->toBe(0)
        ->and(Storage::disk('artifacts')->allFiles())->toBe([])
        ->and(glob(sys_get_temp_dir() . '/yak-note*'))->toBe($temporaryFiles)
        ->and(collect(sandboxCommandsOf($sandboxes))->last())->toBe('yak-browser --session {session} close');
});

it('refuses a picture that is not a PNG', function () {
    $jpeg = function (): string {
        $image = imagecreatetruecolor(1280, 900);
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    };
    [, , $note, $sandboxes] = noteCaptureWorld($jpeg);

    runNoteCapture($note);

    expect($note->refresh()->appAnchor()['screenshotAttachmentId'])->toBeNull()
        ->and(TaskAttachment::query()->count())->toBe(0)
        ->and(Storage::disk('artifacts')->allFiles())->toBe([])
        ->and(collect(sandboxCommandsOf($sandboxes))->last())->toBe('yak-browser --session {session} close');
});

/**
 * A true colour PNG whose first `$noiseRows` rows are random bytes, so the file barely compresses: the costliest picture
 * of its size for the job to read, decode and write again.
 */
function noisyNotePng(int $width, int $height, int $noiseRows): string
{
    $chunk = fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    $blankRow = str_repeat("\0", 1 + 3 * $width);
    $rows = '';

    for ($row = 0; $row < $height; $row++) {
        $rows .= $row < $noiseRows ? "\0" . random_bytes(3 * $width) : $blankRow;
    }

    return "\x89PNG\r\n\x1a\n"
        . $chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))
        . $chunk('IDAT', (string) gzcompress($rows, 1))
        . $chunk('IEND', '');
}

it('decodes the largest picture it accepts well inside a queue worker\'s memory', function () {
    $largest = noisyNotePng(4000, 1000, 640);
    [, , $note] = noteCaptureWorld(fn (): string => $largest, ['anchor' => ['frameWidth' => 4000]]);
    memory_reset_peak_usage();
    $before = memory_get_usage();

    runNoteCapture($note);

    expect(strlen($largest))->toBeGreaterThan(7 * 1024 * 1024)
        ->and(memory_get_peak_usage() - $before)->toBeLessThan(64 * 1024 * 1024)
        ->and($note->refresh()->appAnchor()['screenshotAttachmentId'])->toBe(TaskAttachment::query()->sole()->id);
});

it('refuses a picture just over the pixel or the byte budget', function (Closure $picture) {
    $png = $picture();
    [, , $note, $sandboxes] = noteCaptureWorld(fn (): string => $png, ['anchor' => ['frameWidth' => 4000]]);

    runNoteCapture($note);

    expect($note->refresh()->appAnchor()['screenshotAttachmentId'])->toBeNull()
        ->and($note->body)->toBe('Show who logged each call.')
        ->and(TaskAttachment::query()->count())->toBe(0)
        ->and(Storage::disk('artifacts')->allFiles())->toBe([])
        ->and(collect(sandboxCommandsOf($sandboxes))->last())->toBe('yak-browser --session {session} close');
})->with([
    'pixels' => [fn (): string => notePagePng(4001, 1000)],
    'bytes' => [fn (): string => noisyNotePng(4000, 900, 900)],
]);

it('names the browser session and the remote file with a random suffix', function () {
    [, , $note, $sandboxes, $shell] = noteCaptureWorld();

    runNoteCapture($note);

    $session = str(implode(' ', $sandboxes->calls[0]['arguments']['command']))->after('--session ')->before(' ')->toString();

    expect($session)->toMatch('/^yak-note-' . $note->id . '-[a-z0-9]{16}$/')
        ->and($shell->pulled)->toBe(["/tmp/{$session}.png"]);
});

it('hands out a picture link that opens for a member and stays hidden from anyone who cannot see the thread', function () {
    [$thread, $priya, $note] = noteCaptureWorld();
    $thread->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $priya->id])->save();
    runNoteCapture($note);

    $url = ThreadNotesData::for($thread->refresh(), $priya)['notes'][0]['anchor']['screenshotUrl'];

    $this->actingAs($priya)->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
    $this->actingAs(User::factory()->create(['name' => 'Sam Example']))->get($url)->assertNotFound();
});
