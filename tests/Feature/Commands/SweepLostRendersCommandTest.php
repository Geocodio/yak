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

function taskWithFootage(int $minutesAgo = 30): YakTask
{
    $task = YakTask::factory()->create(['pr_url' => null]);
    Artifact::factory()->for($task, 'task')->create([
        'type' => 'file',
        'role' => 'manifest',
        'filename' => 'manifest.json',
        'disk_path' => "{$task->id}/manifest.json",
        'created_at' => now()->subMinutes($minutesAgo),
    ]);
    Artifact::factory()->for($task, 'task')->create([
        'type' => 'file',
        'role' => 'script',
        'filename' => 'script.json',
        'disk_path' => "{$task->id}/script.json",
        'created_at' => now()->subMinutes($minutesAgo),
    ]);

    return $task;
}

it('queues a render again when no job is left to finish it', function () {
    Queue::fake();
    $task = taskWithFootage();

    $this->artisan('yak:video:sweep-lost-renders')->assertSuccessful();

    Queue::assertPushed(RenderWalkthroughJob::class, fn (RenderWalkthroughJob $job): bool => $job->taskId === $task->id);
    expect(VideoMetric::query()->where('yak_task_id', $task->id)->value('status'))->toBe(VideoMetric::STATUS_REQUEUED)
        ->and(VideoRenderStatus::for($task)->state)->toBe(VideoRenderStatus::Rendering);
});

it('reports the render as failed when it is lost again after the requeue', function () {
    Queue::fake();
    $task = taskWithFootage();
    VideoMetric::create(['yak_task_id' => $task->id, 'status' => VideoMetric::STATUS_REQUEUED, 'render_ms' => 0]);

    $this->artisan('yak:video:sweep-lost-renders')->assertSuccessful();

    Queue::assertNotPushed(RenderWalkthroughJob::class);
    Queue::assertPushed(SendNotificationJob::class);
    expect(VideoRenderStatus::for($task)->state)->toBe(VideoRenderStatus::Failed);
});

it('waits while the render queue still holds work', function () {
    Queue::fake();
    $task = taskWithFootage();
    RenderWalkthroughJob::dispatch(999);

    $this->artisan('yak:video:sweep-lost-renders')->assertSuccessful();

    Queue::assertPushed(RenderWalkthroughJob::class, 1);
    expect(VideoMetric::query()->where('yak_task_id', $task->id)->exists())->toBeFalse();
});

it('leaves fresh footage, finished renders and old history alone', function () {
    Queue::fake();
    taskWithFootage(minutesAgo: 2);
    taskWithFootage(minutesAgo: 60 * 30);
    $rendered = taskWithFootage();
    Artifact::factory()->for($rendered, 'task')->create(['type' => 'video_cut', 'role' => 'cut', 'filename' => 'walkthrough.mp4', 'disk_path' => "{$rendered->id}/walkthrough.mp4"]);
    // Recording footage queues its own thread re-checks; only what the sweep pushes counts here.
    Queue::fake();

    $this->artisan('yak:video:sweep-lost-renders')->assertSuccessful();

    Queue::assertNothingPushed();
});

it('queues a lost legacy storyboard render as the legacy job', function () {
    Queue::fake();
    Storage::fake('artifacts');
    $task = YakTask::factory()->create(['pr_url' => null]);
    $raw = Artifact::factory()->for($task, 'task')->create(['type' => 'video', 'role' => 'raw', 'filename' => 'walkthrough.webm', 'disk_path' => "{$task->id}/walkthrough.webm", 'created_at' => now()->subMinutes(30)]);
    Artifact::factory()->for($task, 'task')->create(['type' => 'file', 'role' => 'manifest', 'filename' => 'storyboard.json', 'disk_path' => "{$task->id}/storyboard.json", 'created_at' => now()->subMinutes(30)]);
    Storage::disk('artifacts')->put("{$task->id}/storyboard.json", '{}');

    $this->artisan('yak:video:sweep-lost-renders')->assertSuccessful();

    Queue::assertPushed(RenderVideoJob::class, fn (RenderVideoJob $job): bool => $job->rawVideoArtifactId === $raw->id);
    Queue::assertNotPushed(RenderWalkthroughJob::class);
});

describe('on Redis', function () {
    afterEach(fn () => stopStartedLocalRedis());

    it('hands a render a dead worker held back to the queue instead of queueing a second one', function () {
        $queue = redisQueueOnLocalServer();
        $task = taskWithFootage();
        $queue->pushRaw(json_encode(['uuid' => 'render-1', 'attempts' => 0]), 'yak-render');
        expect($queue->pop('yak-render'))->not->toBeNull();

        // The worker was killed at its timeout 20 minutes ago.
        $this->travel(20)->minutes();
        $this->artisan('yak:video:sweep-lost-renders')->assertSuccessful();

        $job = $queue->pop('yak-render');
        expect($job?->uuid())->toBe('render-1')
            ->and($job->attempts())->toBe(2)
            ->and(VideoMetric::query()->where('yak_task_id', $task->id)->exists())->toBeFalse();
    });

    it('does not wait for template copies in the same queue', function (string $place, string $job, bool $isRequeued) {
        $queue = redisQueueOnLocalServer();
        $task = taskWithFootage();
        $payload = json_encode(['uuid' => 'job-1', 'displayName' => $job, 'attempts' => 0]);
        $queue->pushRaw($payload, 'yak-render');

        if ($place !== 'waiting') {
            $popped = $queue->pop('yak-render');
            $place === 'released' && $popped?->release(30);
        }

        $this->artisan('yak:video:sweep-lost-renders')->assertSuccessful();

        expect(VideoMetric::query()->where('yak_task_id', $task->id)->where('status', VideoMetric::STATUS_REQUEUED)->exists())->toBe($isRequeued);
    })->with(['waiting', 'running', 'released'])->with([
        'copy' => [CopyTemplateToServerJob::class, true],
        'render' => [RenderWalkthroughJob::class, false],
    ]);

    it('leaves a render a live worker is running alone', function () {
        $queue = redisQueueOnLocalServer();
        $task = taskWithFootage();
        $queue->pushRaw(json_encode(['uuid' => 'render-1', 'attempts' => 0]), 'yak-render');
        expect($queue->pop('yak-render'))->not->toBeNull();

        $this->travel(5)->minutes();
        $this->artisan('yak:video:sweep-lost-renders')->assertSuccessful();

        expect($queue->pop('yak-render'))->toBeNull()
            ->and(VideoMetric::query()->where('yak_task_id', $task->id)->exists())->toBeFalse();
    });
});

it('relies on render jobs never running longer than the render worker allows', function (string $job) {
    // The sweeper treats a render reservation older than 910 s as dead; a longer job timeout would render twice.
    $timeout = (new ReflectionClass($job))->getDefaultProperties()['timeout'] ?? null;

    expect($timeout === null || $timeout <= 900)->toBeTrue();
})->with([RenderWalkthroughJob::class, RenderVideoJob::class]);

it('queues a lost render of footage that was set aside once, then reports it and stops', function () {
    Queue::fake();
    $task = taskWithFootage();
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
