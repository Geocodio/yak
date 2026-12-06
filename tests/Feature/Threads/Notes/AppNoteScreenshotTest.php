<?php

use App\Contracts\SandboxShell;
use App\Enums\ThreadSandboxState;
use App\Events\ThreadEventBroadcast;
use App\Exceptions\SandboxCommandFailed;
use App\Http\Resources\TaskDetailData;
use App\Http\Resources\ThreadComposerData;
use App\Http\Resources\ThreadMessagesData;
use App\Jobs\CaptureAppNoteScreenshotJob;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\ThreadNote;
use App\Models\User;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\ThreadDeleter;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadShell;
use App\Support\AttachmentNumbering;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/NoteTestHelpers.php';

/**
 * A white page picture, as the sandbox's browser writes it.
 */
function notePagePng(int $width = 1280, int $height = 2000): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, (int) imagecolorallocate($image, 255, 255, 255));
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

/**
 * The shell the job pulls the picture with: it writes what `$onPull` gives (or throws what it throws) and records the
 * remote path it was asked for.
 */
function noteFakeShell(Closure $onPull): SandboxShell
{
    return new class($onPull) implements SandboxShell
    {
        /** @var list<string> */
        public array $pulled = [];

        public function __construct(private readonly Closure $onPull) {}

        public function run(string $containerName, string $command, ?int $timeout = null, bool $asRoot = false, ?string $input = null, ?callable $output = null): ProcessResult
        {
            return Process::result();
        }

        public function pullFile(string $containerName, string $remotePath, string $localPath): void
        {
            $this->pulled[] = $remotePath;
            file_put_contents($localPath, ($this->onPull)($localPath));
        }

        public function pullDirectory(string $containerName, string $remotePath, string $localPath): void {}

        public function pushFile(string $containerName, string $localPath, string $remotePath): void {}

        public function fileExists(string $containerName, string $path): bool
        {
            return false;
        }
    };
}

/**
 * A thread with a running sandbox, a dev server that answered on port 5173 and one app note, with the browser and the
 * pull faked. The job has not run yet.
 *
 * @return array{0: Thread, 1: User, 2: ThreadNote, 3: FakeSandboxManager, 4: SandboxShell}
 */
function noteCaptureWorld(?Closure $onPull = null, array $notePayload = []): array
{
    Storage::fake('artifacts');
    Queue::fake([CaptureAppNoteScreenshotJob::class]);
    [$thread, $priya] = appNotesWorld();
    Cache::put("thread-preview:ready:{$thread->id}", ['port' => 5173, 'at' => now()->getTimestamp()], 60);
    postNote($thread, $priya, appNotePayload($notePayload))->assertCreated();

    $sandboxes = new FakeSandboxManager;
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
 * @return list<string> the commands the job ran in the sandbox, as one line each
 */
function sandboxCommandsOf(FakeSandboxManager $sandboxes): array
{
    return array_values(array_map(fn (array $call): string => implode(' ', $call['arguments']['command']), array_filter($sandboxes->calls, fn (array $call): bool => $call['operation'] === 'exec')));
}

it('stores a marked picture of the page and links it to the note', function () {
    [$thread, , $note, $sandboxes, $shell] = noteCaptureWorld();
    Event::fake([ThreadEventBroadcast::class]);

    runNoteCapture($note);

    $attachment = TaskAttachment::query()->sole();
    $image = imagecreatefromstring((string) Storage::disk('artifacts')->get($attachment->disk_path));
    $x = (int) round(40.5);
    $y = 320;

    expect(sandboxCommandsOf($sandboxes))->toBe([
        'yak-browser --session yak-note-' . $note->id . ' set viewport 1280 900',
        'yak-browser --session yak-note-' . $note->id . ' open http://localhost:5173/contacts/northwind',
        'yak-browser --session yak-note-' . $note->id . ' wait 1500',
        'yak-browser --session yak-note-' . $note->id . ' screenshot --full /tmp/yak-note-' . $note->id . '.png',
        'rm -f /tmp/yak-note-' . $note->id . '.png',
        'yak-browser --session yak-note-' . $note->id . ' close',
    ])
        ->and($shell->pulled)->toBe(['/tmp/yak-note-' . $note->id . '.png'])
        ->and($attachment->context)->toBe(TaskAttachment::CONTEXT_NOTE_SCREENSHOT)
        ->and($attachment->mime_type)->toBe('image/png')
        ->and($attachment->original_name)->toBe('note-1.png')
        ->and($attachment->yak_task_id)->toBe($thread->headTask()->id)
        ->and(imagesx($image))->toBeLessThanOrEqual(1280)
        ->and(imagesy($image))->toBeLessThanOrEqual(1600)
        ->and(imagecolorat($image, $x - 2, $y + 10))->toBe(0x2563EB)
        ->and(imagecolorat($image, $x + 10, $y + 24))->toBe(0xFFFFFF)
        ->and($note->refresh()->appAnchor()['screenshotAttachmentId'])->toBe($attachment->id);
    Event::assertDispatchedTimes(ThreadEventBroadcast::class, 1);
    Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $broadcast): bool => $broadcast->type === 'notes.changed');
});

it('crops a long page to 1600 pixels starting 400 above the element', function () {
    [, , $note] = noteCaptureWorld(notePayload: ['anchor' => ['rect' => ['x' => 100, 'y' => 1500, 'width' => 200, 'height' => 40]]]);

    runNoteCapture($note);

    $attachment = TaskAttachment::query()->sole();
    $image = imagecreatefromstring((string) Storage::disk('artifacts')->get($attachment->disk_path));

    expect(imagesy($image))->toBe(900)
        ->and(imagecolorat($image, 98, 400 + 10))->toBe(0x2563EB);
});

it('builds the address from localhost and the stored path', function () {
    [, , $note, $sandboxes] = noteCaptureWorld(notePayload: ['anchor' => ['path' => '/a/b?x=1&y=2']]);

    runNoteCapture($note);

    $open = collect(sandboxCommandsOf($sandboxes))->first(fn (string $command): bool => str_contains($command, ' open '));

    expect($open)->toBe('yak-browser --session yak-note-' . $note->id . ' open http://localhost:5173/a/b?x=1&y=2');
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
        $sandboxes->queueExecResult(Process::result(errorOutput: 'no browser', exitCode: 1));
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
        ->and(collect(sandboxCommandsOf($sandboxes))->last())->toBe('yak-browser --session yak-note-' . $note->id . ' close');
})->with(['screenshot', 'exec', 'size', 'png']);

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
