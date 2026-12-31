<?php

use App\Jobs\RenderVideoJob;
use App\Jobs\RenderWalkthroughJob;
use App\Jobs\Sandboxes\CopyTemplateToServerJob;
use App\Jobs\SendNotificationJob;
use App\Models\Artifact;
use App\Models\VideoMetric;
use App\Models\YakTask;
use App\Support\Tasks\VideoRenderStatus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(fn () => Storage::fake('artifacts'));

function videoArtifact(YakTask $task, string $type, string $role, string $filename, array $attributes = []): Artifact
{
    return Artifact::factory()->for($task, 'task')->create([
        'type' => $type, 'role' => $role, 'filename' => basename($filename), 'disk_path' => "{$task->id}/{$filename}", ...$attributes,
    ]);
}

/** Footage of a walkthrough whose render is still owed. */
function owedRender(int $minutesAgo = 30): YakTask
{
    $task = YakTask::factory()->create(['pr_url' => null]);
    videoArtifact($task, 'file', 'manifest', 'manifest.json', ['created_at' => now()->subMinutes($minutesAgo)]);
    videoArtifact($task, 'file', 'script', 'script.json', ['created_at' => now()->subMinutes($minutesAgo)]);

    return $task;
}

/** A recording of the legacy kind, with its storyboard. */
function storyboardVideo(string $createdAt = '2026-03-01 10:00:00', ?YakTask $task = null): Artifact
{
    $task ??= YakTask::factory()->success()->create(['pr_url' => null]);
    Storage::disk('artifacts')->put("{$task->id}/walkthrough.webm", 'webm');
    Storage::disk('artifacts')->put("{$task->id}/storyboard.json", '{}');

    return videoArtifact($task, 'video', 'raw', 'walkthrough.webm', ['created_at' => $createdAt]);
}

function renderStatusRows(YakTask $task): array
{
    return VideoMetric::query()->where('yak_task_id', $task->id)->pluck('status')->all();
}

it('queues a lost render once more, then reports it as failed', function () {
    Queue::fake();
    $task = owedRender();

    $this->artisan('yak:video:sweep-lost-renders')->expectsOutput("Task #{$task->id}: render queued again")->assertSuccessful();

    Queue::assertPushed(RenderWalkthroughJob::class, fn (RenderWalkthroughJob $job): bool => $job->taskId === $task->id);
    expect(renderStatusRows($task))->toBe([VideoMetric::STATUS_REQUEUED])
        ->and(VideoRenderStatus::for($task)->state)->toBe(VideoRenderStatus::Rendering);

    Queue::fake();
    $this->artisan('yak:video:sweep-lost-renders')->assertSuccessful();

    Queue::assertNotPushed(RenderWalkthroughJob::class);
    Queue::assertPushed(SendNotificationJob::class, 1);
    expect(VideoRenderStatus::for($task)->state)->toBe(VideoRenderStatus::Failed);
});

it('handles footage that was set aside once, then reports it and stops', function () {
    Queue::fake();
    $task = owedRender();
    $task->artifacts()->where('role', 'manifest')->update(['role' => 'waiting_manifest']);
    $task->artifacts()->where('role', 'script')->update(['role' => 'waiting_script']);

    $this->artisan('yak:video:sweep-lost-renders')->assertSuccessful();
    Queue::assertPushed(RenderWalkthroughJob::class, 1);

    Queue::fake();
    $this->artisan('yak:video:sweep-lost-renders')->assertSuccessful();
    Queue::assertNotPushed(RenderWalkthroughJob::class);
    Queue::assertPushed(SendNotificationJob::class, 1);

    Queue::fake();
    $this->artisan('yak:video:sweep-lost-renders')->assertSuccessful();
    Queue::assertNothingPushed();
});

it('waits while the render queue still holds work', function () {
    Queue::fake();
    $task = owedRender();
    RenderWalkthroughJob::dispatch(999);

    $this->artisan('yak:video:sweep-lost-renders')->assertSuccessful();

    Queue::assertPushed(RenderWalkthroughJob::class, 1);
    expect(renderStatusRows($task))->toBe([]);
});

it('leaves fresh footage, finished renders and old history alone', function () {
    Queue::fake();
    owedRender(minutesAgo: 2);
    owedRender(minutesAgo: 60 * 30);
    videoArtifact(owedRender(), 'video_cut', 'cut', 'walkthrough.mp4');
    // Recording footage queues its own thread checks; only what the sweep pushes counts here.
    Queue::fake();

    $this->artisan('yak:video:sweep-lost-renders')->assertSuccessful();

    Queue::assertNothingPushed();
});

it('queues a lost legacy render as the legacy job, and only with its storyboard', function (bool $hasStoryboard) {
    Queue::fake();
    $raw = storyboardVideo(now()->subMinutes(30)->toDateTimeString());
    videoArtifact($raw->task, 'file', 'manifest', 'storyboard.json', ['created_at' => now()->subMinutes(30)]);
    if (! $hasStoryboard) {
        Storage::disk('artifacts')->delete("{$raw->yak_task_id}/storyboard.json");
    }

    $this->artisan('yak:video:sweep-lost-renders')->assertSuccessful();

    Queue::assertPushed(RenderVideoJob::class, $hasStoryboard ? 1 : 0);
    Queue::assertNotPushed(RenderWalkthroughJob::class);
})->with([true, false]);

it('keeps render jobs shorter than the timeout of the render worker', function (string $job) {
    // The sweep treats a reservation older than 910 s as dead; a longer job would render twice.
    expect((new ReflectionClass($job))->getDefaultProperties()['timeout'] ?? 0)->toBeLessThanOrEqual(900);
})->with([RenderWalkthroughJob::class, RenderVideoJob::class]);

describe('on Redis', function () {
    afterEach(fn () => stopStartedLocalRedis());

    it('hands a render of a dead worker back to the queue and leaves one that still runs', function (int $minutes, bool $isHandedBack) {
        $queue = redisQueueOnLocalServer();
        $task = owedRender();
        $queue->pushRaw(json_encode(['uuid' => 'render-1', 'attempts' => 0]), 'yak-render');
        expect($queue->pop('yak-render'))->not->toBeNull();

        $this->travel($minutes)->minutes();
        $this->artisan('yak:video:sweep-lost-renders')->assertSuccessful();

        expect($queue->pop('yak-render')?->uuid())->toBe($isHandedBack ? 'render-1' : null)
            ->and(renderStatusRows($task))->toBe([]);
    })->with(['killed 20 minutes ago' => [20, true], 'running for 5 minutes' => [5, false]]);

    it('does not wait for copies of templates in the same queue', function (string $place, string $job, bool $isRequeued) {
        $queue = redisQueueOnLocalServer();
        $task = owedRender();
        $queue->pushRaw(json_encode(['uuid' => 'job-1', 'displayName' => $job, 'attempts' => 0]), 'yak-render');
        if ($place !== 'waiting') {
            $popped = $queue->pop('yak-render');
            $place === 'released' && $popped?->release(30);
        }

        $this->artisan('yak:video:sweep-lost-renders')->assertSuccessful();

        expect(renderStatusRows($task))->toBe($isRequeued ? [VideoMetric::STATUS_REQUEUED] : []);
    })->with(['waiting', 'running', 'released'])->with([
        'copy' => [CopyTemplateToServerJob::class, true],
        'render' => [RenderWalkthroughJob::class, false],
    ]);
});

it('renders again what has footage but no cut, by the kind of the footage', function () {
    Queue::fake();
    $legacy = storyboardVideo();
    // The persister gives storyboard.json the role `manifest`, the same as a manifest.json.
    videoArtifact($legacy->task, 'file', 'manifest', 'storyboard.json');
    $done = storyboardVideo();
    videoArtifact($done->task, 'video_cut', 'cut', 'reviewer-cut.mp4', ['created_at' => '2026-03-01 10:05:00']);
    $noStoryboard = YakTask::factory()->success()->create();
    videoArtifact($noStoryboard, 'video', 'raw', 'walkthrough.webm');
    $manifest = YakTask::factory()->success()->create();
    $manifestArtifact = videoArtifact($manifest, 'file', 'manifest', 'manifest.json', ['created_at' => '2026-03-01 10:00:00']);
    $finished = YakTask::factory()->success()->create();
    videoArtifact($finished, 'file', 'manifest', 'manifest.json', ['created_at' => '2026-03-01 10:00:00']);
    videoArtifact($finished, 'video_cut', 'cut', 'walkthrough.mp4', ['created_at' => '2026-03-01 10:05:00']);
    $setAside = YakTask::factory()->success()->create();
    videoArtifact($setAside, 'file', 'waiting_manifest', 'walkthroughs/1/manifest.json');
    Queue::fake();

    $this->artisan('yak:video:rerender', ['--dry-run' => true])
        ->expectsOutput("Task #{$legacy->yak_task_id}: walkthrough.webm (artifact {$legacy->id})")
        ->expectsOutput("Task #{$manifest->id}: v3 walkthrough (manifest artifact {$manifestArtifact->id})")
        ->expectsOutputToContain('Would dispatch 1 render(s)')
        ->expectsOutputToContain('Would dispatch 2 v3 walkthrough(s)')
        ->assertSuccessful();
    Queue::assertNothingPushed();

    $this->artisan('yak:video:rerender')->expectsOutputToContain('Dispatched 1 render(s)')->expectsOutputToContain('Dispatched 2 v3 walkthrough(s)')->assertSuccessful();

    Queue::assertPushed(RenderVideoJob::class, 1);
    Queue::assertPushed(RenderVideoJob::class, fn (RenderVideoJob $job): bool => $job->rawVideoArtifactId === $legacy->id);
    expect(Queue::pushed(RenderWalkthroughJob::class)->pluck('taskId')->sort()->values()->all())->toBe([$manifest->id, $setAside->id]);
});

it('limits a rerender by task and by date', function () {
    Queue::fake();
    $old = storyboardVideo('2026-02-01 10:00:00');
    $recent = storyboardVideo('2026-03-01 10:00:00');
    $oldManifest = videoArtifact(YakTask::factory()->create(), 'file', 'manifest', 'manifest.json', ['created_at' => '2026-02-01 10:00:00']);
    $recentManifest = videoArtifact(YakTask::factory()->create(), 'file', 'manifest', 'manifest.json', ['created_at' => '2026-03-01 10:00:00']);
    $rendered = fn (): array => [Queue::pushed(RenderVideoJob::class)->pluck('rawVideoArtifactId')->all(), Queue::pushed(RenderWalkthroughJob::class)->pluck('taskId')->all()];

    Queue::fake();
    $this->artisan('yak:video:rerender', ['--failed-since' => '2026-02-12'])->assertSuccessful();
    expect($rendered())->toBe([[$recent->id], [$recentManifest->yak_task_id]]);

    Queue::fake();
    $this->artisan('yak:video:rerender', ['--task' => $old->yak_task_id])->assertSuccessful();
    expect($rendered())->toBe([[$old->id], []]);

    Queue::fake();
    $this->artisan('yak:video:rerender', ['--task' => $oldManifest->yak_task_id])->assertSuccessful();
    expect($rendered())->toBe([[], [$oldManifest->yak_task_id]]);
});

function storedArtifact(YakTask $task, string $type, string $role, string $filename, array $attributes = []): Artifact
{
    Storage::disk('artifacts')->put("{$task->id}/{$filename}", 'x');

    return videoArtifact($task, $type, $role, $filename, $attributes);
}

it('prunes raw footage, shots and voiceover once the cut is past retention', function () {
    config()->set('yak.video.raw_retention_days', 30);
    $make = function (?int $cutDaysAgo): array {
        $task = YakTask::factory()->success()->create();
        $files = [
            'raw' => storedArtifact($task, 'video', 'raw', 'walkthrough.webm', ['created_at' => now()->subDays(60)]),
            'shot' => storedArtifact($task, 'file', 'shot', 'shots/a.webm'),
            'voiceover' => storedArtifact($task, 'file', 'voiceover', 'vo/a.mp3'),
            'still' => storedArtifact($task, 'file', 'still', 'stills/a.png'),
            'manifest' => storedArtifact($task, 'file', 'manifest', 'storyboard.json'),
        ];
        if ($cutDaysAgo !== null) {
            $files['cut'] = storedArtifact($task, 'video_cut', 'cut', 'reviewer-cut.mp4', ['created_at' => now()->subDays($cutDaysAgo)]);
        }

        return $files;
    };
    [$old, $fresh, $uncut] = [$make(31), $make(29), $make(null)];
    $remaining = fn (array $files): array => array_keys(array_filter($files, fn (Artifact $file): bool => Artifact::find($file->id) !== null && Storage::disk('artifacts')->exists($file->disk_path)));

    $this->artisan('yak:video:prune', ['--dry-run' => true])
        ->expectsOutput("Task #{$old['raw']->yak_task_id}: {$old['raw']->disk_path}")
        ->expectsOutputToContain('Would prune 3 artifact(s)')
        ->assertSuccessful();
    expect($remaining($old))->toBe(['raw', 'shot', 'voiceover', 'still', 'manifest', 'cut']);

    $this->artisan('yak:video:prune')->expectsOutputToContain('Pruned 3 artifact(s) (cut older than 30 days)')->assertSuccessful();

    expect($remaining($old))->toBe(['still', 'manifest', 'cut'])
        ->and(Storage::disk('artifacts')->exists($old['raw']->disk_path))->toBeFalse()
        ->and(Storage::disk('artifacts')->exists($old['shot']->disk_path))->toBeFalse()
        ->and($remaining($fresh))->toBe(['raw', 'shot', 'voiceover', 'still', 'manifest', 'cut'])
        ->and($remaining($uncut))->toBe(['raw', 'shot', 'voiceover', 'still', 'manifest']);
});
