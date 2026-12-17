<?php

use App\Jobs\RenderWalkthroughJob;
use App\Jobs\SendNotificationJob;
use App\Models\Artifact;
use App\Models\VideoMetric;
use App\Models\YakTask;
use App\Support\Tasks\VideoRenderStatus;
use Illuminate\Support\Facades\Queue;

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

    $this->artisan('yak:video:sweep-lost-renders')->assertSuccessful();

    Queue::assertNothingPushed();
});
