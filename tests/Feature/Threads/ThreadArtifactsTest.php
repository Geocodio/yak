<?php

use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Http\Resources\ThreadWalkthroughData;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\RenderWalkthroughJob;
use App\Models\Artifact;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\VideoMetric;
use App\Models\YakTask;
use App\Services\SandboxArtifactCollector;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\ThreadArtifacts;
use App\Services\Threads\TurnFinisher;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

beforeEach(function () {
    Storage::fake('artifacts');
    Queue::fake();
    $this->sandboxes = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $this->sandboxes);
    $this->thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running]);
    $this->task = YakTask::factory()->create(['thread_id' => $this->thread->id]);
});

/** Queues the sandbox answers for a `.yak-artifacts` folder holding the given files. */
function queueRecording(FakeSandboxManager $sandboxes, array $files, ?string $archive = null): void
{
    $source = sys_get_temp_dir() . '/yak-rec-' . uniqid();

    foreach ($files as $name => $content) {
        File::ensureDirectoryExists(dirname("{$source}/.yak-artifacts/{$name}"));
        File::put("{$source}/.yak-artifacts/{$name}", $content);
    }

    $archive ??= Process::run(['tar', '-cf', '-', '-C', $source, '.yak-artifacts'])->output();
    File::deleteDirectory($source);

    $sandboxes->queueExecResult(Process::result('', '', 0));
    $sandboxes->queueExecResult(Process::result());
    $sandboxes->queueExecResult(Process::result(strlen($archive) . "\n/tmp/yak-pull.test"));
    $sandboxes->queueExecResult(Process::result(base64_encode($archive)));
}

it('persists the recording on the thread task, dispatches the render and clears the sandbox folder', function () {
    queueRecording($this->sandboxes, [
        'script.json' => '{}',
        'manifest.json' => json_encode(['version' => 3, 'screenshots' => []]),
        'shots/intro.webm' => 'video',
    ]);

    app(ThreadArtifacts::class)->collect($this->thread);

    expect($this->task->artifacts()->role('script')->exists())->toBeTrue()
        ->and($this->task->artifacts()->role('manifest')->exists())->toBeTrue()
        ->and($this->task->artifacts()->role('shot')->exists())->toBeTrue();
    Queue::assertPushed(RenderWalkthroughJob::class, fn ($job) => $job->taskId === $this->task->id);

    $commands = collect($this->sandboxes->calls)->pluck('arguments.command.2');
    expect($commands->last())->toContain("find '/workspace/.yak-artifacts'")->toContain('! -name shared');
});

it('replaces an older recording with a newer one', function () {
    Storage::disk('artifacts')->put("{$this->task->id}/script.json", 'old');
    $old = Artifact::create(['yak_task_id' => $this->task->id, 'type' => 'file', 'role' => 'script', 'filename' => 'script.json', 'disk_path' => "{$this->task->id}/script.json", 'size_bytes' => 3]);

    queueRecording($this->sandboxes, ['script.json' => 'new', 'manifest.json' => json_encode(['version' => 3])]);

    app(ThreadArtifacts::class)->collect($this->thread);

    expect(Artifact::find($old->id))->toBeNull()
        ->and($this->task->artifacts()->role('script')->count())->toBe(1)
        ->and(Storage::disk('artifacts')->get("{$this->task->id}/script.json"))->toBe('new');
});

it('collects nothing when the sandbox has no artifacts folder', function () {
    $this->sandboxes->queueExecResult(Process::result('', '', 1));

    app(ThreadArtifacts::class)->collect($this->thread);

    expect(Artifact::query()->count())->toBe(0)
        ->and($this->sandboxes->calls)->toHaveCount(1);
    Queue::assertNothingPushed();
});

it('collects when a turn ends', function () {
    $fakes = fakeTurnCollaborators();
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'yak_task_id' => $this->task->id, 'turn_state' => TurnState::Running]);
    $artifacts = Mockery::mock(ThreadArtifacts::class);
    $artifacts->shouldReceive('openPullRequestIfRequested')->once();
    $artifacts->shouldReceive('collect')->once()->with(Mockery::on(fn (Thread $thread) => $thread->is($this->thread)), Mockery::on(fn (TaskRun $finished) => $finished->is($run)));
    app()->instance(ThreadArtifacts::class, $artifacts);
    $sessions = Mockery::mock(SessionFileSync::class);
    $sessions->shouldReceive('syncFromSandbox')->once();
    app()->instance(SessionFileSync::class, $sessions);

    $events = [];
    $finisher = app(TurnFinisher::class);
    $finisher->finish($this->thread, $run, TurnState::Completed, $events);
    $finisher->dispatch($events);
});

it('refreshes the body of an open pull request when screenshots were collected', function () {
    $this->task->update(['pr_url' => 'https://github.com/acme/web/pull/9']);
    queueRecording($this->sandboxes, ['screenshots/form.png' => 'png']);

    app(ThreadArtifacts::class)->collect($this->thread);

    Queue::assertPushed(CreatePullRequestJob::class, fn (CreatePullRequestJob $job) => $job->refreshOnly);
});

it('pulls only the referenced shared files mid-turn and skips one that is missing', function () {
    // flow.png: its size, then one chunk. missing.png: not a regular file.
    $this->sandboxes->queueExecResult(Process::result("3\n/tmp/yak-pull.test"));
    $this->sandboxes->queueExecResult(Process::result(base64_encode('png')));
    $this->sandboxes->queueExecResult(Process::result());
    $this->sandboxes->queueExecResult(Process::result(exitCode: 1));

    app(ThreadArtifacts::class)->collectShared($this->thread, ['flow.png', 'missing.png']);

    $commands = collect($this->sandboxes->calls)->map(fn (array $call): string => implode(' ', $call['arguments']['command'] ?? []));

    expect($this->task->artifacts()->shared()->pluck('filename')->all())->toBe(['flow.png'])
        ->and(Storage::disk('artifacts')->get($this->task->artifacts()->shared()->first()->disk_path))->toBe('png')
        ->and($commands->filter(fn (string $command): bool => str_contains($command, 'tar ') || str_contains($command, 'rm -rf'))->all())->toBe([])
        ->and($commands->first())->toContain('/workspace/.yak-artifacts/shared/flow.png');
});

it('never pulls a name that leaves the shared folder', function () {
    app(ThreadArtifacts::class)->collectShared($this->thread, ['..', '.hidden', 'a/b.png']);

    expect($this->sandboxes->calls)->toBe([]);
});

it('runs one collection per task at a time so a second collector cannot move files out from under the first', function () {
    $ran = false;
    $heldElsewhere = Cache::lock("artifacts:collect:{$this->task->id}", 60);
    $heldElsewhere->get();

    expect(fn () => SandboxArtifactCollector::exclusive($this->task, function () use (&$ran): void {
        $ran = true;
    }, waitSeconds: 0))->toThrow(LockTimeoutException::class);
    expect($ran)->toBeFalse();

    $heldElsewhere->release();

    expect(SandboxArtifactCollector::exclusive($this->task, fn (): string => 'done', waitSeconds: 0))->toBe('done');
});

it('waits for the per-task collection lock before pulling shared files mid-turn', function () {
    $heldElsewhere = Cache::lock("artifacts:collect:{$this->task->id}", 60);
    $heldElsewhere->get();

    expect(fn () => app(ThreadArtifacts::class)->collectShared($this->thread, ['flow.png'], waitSeconds: 0))->toThrow(LockTimeoutException::class)
        ->and($this->sandboxes->calls)->toBe([]);

    $heldElsewhere->release();
});

/** Queues the size and one chunk the sandbox answers when a single shared file is pulled mid-turn. */
function queuePulledFile(FakeSandboxManager $sandboxes, string $content): void
{
    $sandboxes->queueExecResult(Process::result(strlen($content) . "\n/tmp/yak-pull.test"));
    $sandboxes->queueExecResult(Process::result(base64_encode($content)));
}

it('stores the running turn on a file version saved while Claude asks a question', function () {
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'yak_task_id' => $this->task->id, 'turn_state' => TurnState::Running]);
    queuePulledFile($this->sandboxes, 'one');
    app(ThreadArtifacts::class)->collectShared($this->thread, ['flow.csv']);
    queuePulledFile($this->sandboxes, 'two, longer');
    app(ThreadArtifacts::class)->collectShared($this->thread, ['flow.csv'], $run);

    expect($this->task->artifacts()->shared()->sole()->versions()->sole()->task_run_id)->toBe($run->id);
});

it('keeps that run when the turn-end collection sees the same file unchanged', function () {
    $questionRun = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'yak_task_id' => $this->task->id, 'turn_state' => TurnState::Running]);
    $endRun = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'yak_task_id' => $this->task->id, 'turn_state' => TurnState::Running]);
    queuePulledFile($this->sandboxes, 'one');
    app(ThreadArtifacts::class)->collectShared($this->thread, ['flow.csv']);
    queuePulledFile($this->sandboxes, 'two, longer');
    app(ThreadArtifacts::class)->collectShared($this->thread, ['flow.csv'], $questionRun);

    queueRecording($this->sandboxes, ['shared/flow.csv' => 'two, longer']);
    app(ThreadArtifacts::class)->collect($this->thread, $endRun);

    $file = $this->task->artifacts()->shared()->sole();
    expect($file->versions()->count())->toBe(1)->and($file->versions()->sole()->task_run_id)->toBe($questionRun->id);
});

/** A recording turn in the given state, with the files of a shoot that was under way in the sandbox. */
function recordingWithFootage(TurnState $state, ?string $archive = null): TaskRun
{
    $test = test();
    $run = TaskRun::factory()->create(['thread_id' => $test->thread->id, 'yak_task_id' => $test->task->id, 'turn_state' => $state]);
    ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => 'prompt', 'state' => 'completed', 'text' => 'Record', 'intent' => 'record_walkthrough']);
    // The parts that are dropped are removed in the sandbox first; here they stay, as if that had failed.
    $test->sandboxes->queueExecResult(Process::result());
    queueRecording($test->sandboxes, [
        'script.json' => '{}',
        'manifest.json' => json_encode(['version' => 3, 'screenshots' => [['id' => 'form', 'caption' => 'The form']]]),
        'shots/intro.webm' => 'video',
        'stills/intro.png' => 'png',
        'screenshots/form.png' => 'png',
        'shared/report.csv' => 'a,b',
    ], $archive);

    return $run;
}

/** A finished walkthrough from before, with its video and a render that failed after it. */
function earlierVideo(): Artifact
{
    $task = test()->task;
    Storage::disk('artifacts')->put("{$task->id}/walkthrough.mp4", 'cut');

    return Artifact::create(['yak_task_id' => $task->id, 'type' => 'video_cut', 'role' => 'cut', 'filename' => 'walkthrough.mp4', 'disk_path' => "{$task->id}/walkthrough.mp4", 'size_bytes' => 3]);
}

it('keeps the screenshots and drops the video when the filming was skipped or the recording was stopped', function (TurnState $state, bool $isSkipped) {
    $this->thread->update(['walkthrough_filming_skipped_at' => $isSkipped ? now() : null]);

    app(ThreadArtifacts::class)->collect($this->thread, recordingWithFootage($state));

    expect($this->task->artifacts()->pluck('role')->sort()->values()->all())->toBe(['screenshot', 'shared'])
        ->and($this->task->artifacts()->role('screenshot')->sole()->caption)->toBe('The form')
        ->and(ThreadWalkthroughData::for($this->thread->refresh()))->toMatchArray(['number' => 1, 'isRendering' => false, 'isRenderFailed' => false, 'video' => null]);
    Queue::assertNotPushed(RenderWalkthroughJob::class);
})->with(['skipped' => [TurnState::Completed, true], 'stopped' => [TurnState::Interrupted, false]]);

it('moves the earlier video to its own version when a new walkthrough has only screenshots', function () {
    $this->thread->update(['walkthrough_filming_skipped_at' => now()]);
    earlierVideo();
    VideoMetric::create(['yak_task_id' => $this->task->id, 'status' => VideoMetric::STATUS_FAILED, 'render_ms' => 0, 'error' => 'Out of memory']);

    app(ThreadArtifacts::class)->collect($this->thread, recordingWithFootage(TurnState::Completed));

    expect(ThreadWalkthroughData::for($this->thread->refresh()))->toMatchArray(['number' => 2, 'isRenderFailed' => false, 'video' => null])
        ->and(ThreadWalkthroughData::earlier($this->thread)[0]['video'])->not->toBeNull();
});

it('leaves an earlier video alone when a later recording is stopped halfway', function () {
    $cut = earlierVideo();

    app(ThreadArtifacts::class)->collect($this->thread, recordingWithFootage(TurnState::Interrupted));

    expect($this->task->artifacts()->pluck('role')->sort()->values()->all())->toBe(['cut', 'shared'])
        ->and($cut->fresh())->not->toBeNull();
});

it('collects nothing of a recording that starts again later', function () {
    $this->thread->update(['walkthrough_requested_at' => now()]);

    app(ThreadArtifacts::class)->collect($this->thread, recordingWithFootage(TurnState::Interrupted));

    expect($this->task->artifacts()->pluck('role')->all())->toBe(['shared']);
    Queue::assertNotPushed(RenderWalkthroughJob::class);
});

it('never follows a link of the sandbox to other files on the host', function (string $link) {
    $disk = Storage::disk('artifacts');
    $disk->put('999/shots/other.webm', 'of another thread');
    $source = sys_get_temp_dir() . '/yak-link-' . uniqid();

    if ($link === '.yak-artifacts') {
        File::ensureDirectoryExists($source);
        symlink($disk->path('999'), "{$source}/.yak-artifacts");
    } else {
        File::ensureDirectoryExists("{$source}/.yak-artifacts/screenshots");
        File::put("{$source}/.yak-artifacts/screenshots/form.png", 'png');
        symlink($disk->path('999/shots'), "{$source}/.yak-artifacts/{$link}");
    }

    $archive = Process::run(['tar', '-cf', '-', '-C', $source, '.yak-artifacts'])->output();
    $run = recordingWithFootage(TurnState::Interrupted, $archive);

    app(ThreadArtifacts::class)->collect($this->thread, $run);

    expect($disk->get('999/shots/other.webm'))->toBe('of another thread')
        ->and($this->task->artifacts()->role('shot')->count())->toBe(0);
})->with(['shots', 'stills', 'screenshots/more', '.yak-artifacts']);

it('keeps nothing that the archive holds beside the artifacts folder', function () {
    $disk = Storage::disk('artifacts');
    $disk->put('999/shots/other.webm', 'of another thread');
    $source = sys_get_temp_dir() . '/yak-beside-' . uniqid();
    File::ensureDirectoryExists("{$source}/.yak-artifacts/screenshots");
    File::put("{$source}/.yak-artifacts/screenshots/form.png", 'png');
    symlink($disk->path('999/shots'), "{$source}/screenshots");
    $archive = Process::run(['tar', '-cf', '-', '-C', $source, 'screenshots', '.yak-artifacts'])->output();
    queueRecording($this->sandboxes, [], $archive);

    app(ThreadArtifacts::class)->collect($this->thread);

    expect($disk->allFiles('999'))->toBe(['999/shots/other.webm'])
        ->and(is_link($disk->path("{$this->task->id}/screenshots")))->toBeFalse()
        ->and($this->task->artifacts()->role('screenshot')->count())->toBe(1)
        ->and(glob($disk->path("{$this->task->id}/.pull-*")))->toBe([]);
});

it('leaves an earlier walkthrough of screenshots alone when a later recording is stopped halfway', function () {
    Storage::disk('artifacts')->put("{$this->task->id}/screenshots/done.png", 'done');
    $earlier = Artifact::create(['yak_task_id' => $this->task->id, 'type' => 'screenshot', 'role' => 'screenshot', 'filename' => 'done.png', 'disk_path' => "{$this->task->id}/screenshots/done.png", 'size_bytes' => 4]);

    app(ThreadArtifacts::class)->collect($this->thread, recordingWithFootage(TurnState::Interrupted));

    expect($this->task->artifacts()->role('screenshot')->sole()->is($earlier))->toBeTrue();
});

it('removes the footage in the sandbox before the copy that a person waits for', function () {
    app(ThreadArtifacts::class)->collect($this->thread, recordingWithFootage(TurnState::Interrupted));

    $commands = collect($this->sandboxes->calls)->pluck('arguments.command.2');

    expect($commands[0])->toBe("cd '/workspace/.yak-artifacts' && rm -rf -- script.json shots stills vo")
        ->and($commands->search(fn (?string $command): bool => str_contains((string) $command, 'tar -cf')))->toBeGreaterThan(0);
});

it('sets the earlier footage aside only while it has no video, whatever its render did so far', function (string $render, bool $isKept) {
    $this->thread->update(['walkthrough_filming_skipped_at' => now()]);
    $metric = fn (string $status) => VideoMetric::create(['yak_task_id' => $this->task->id, 'status' => $status, 'render_ms' => 0]);

    if ($render === 'an older one failed') {
        $metric(VideoMetric::STATUS_FAILED);
        $this->travel(5)->minutes();
    }

    foreach (['script' => 'script.json', 'manifest' => 'manifest.json', 'shot' => 'shots/intro.webm'] as $role => $file) {
        Storage::disk('artifacts')->put("{$this->task->id}/{$file}", 'earlier');
        Artifact::create(['yak_task_id' => $this->task->id, 'type' => 'file', 'role' => $role, 'filename' => basename($file), 'disk_path' => "{$this->task->id}/{$file}", 'size_bytes' => 7]);
    }

    match ($render) {
        'done' => earlierVideo(),
        'one try failed' => $metric(VideoMetric::STATUS_FAILED),
        default => null,
    };

    app(ThreadArtifacts::class)->collect($this->thread, recordingWithFootage(TurnState::Completed));

    $footage = $this->task->artifacts()->whereIn('role', ['script', 'manifest', 'shot', 'waiting_script', 'waiting_manifest', 'waiting_shot'])->orderBy('id')->get();
    expect($footage->pluck('role')->all())->toBe($isKept ? ['waiting_script', 'waiting_manifest', 'waiting_shot'] : [])
        ->and($footage->every(fn (Artifact $artifact): bool => Storage::disk('artifacts')->get($artifact->disk_path) === 'earlier'))->toBeTrue()
        // The earlier version has no screenshots here, so without a video it has nothing to show.
        ->and(ThreadWalkthroughData::earlier($this->thread->refresh()))->toHaveCount($isKept ? 0 : 1);
})->with([
    'the render has not run' => ['due', true],
    'one try failed' => ['one try failed', true],
    'the render of an older recording failed' => ['an older one failed', true],
    'the video is there' => ['done', false],
]);
