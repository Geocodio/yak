<?php

use App\Enums\NotificationType;
use App\Jobs\RenderVideoJob;
use App\Jobs\SendNotificationJob;
use App\Models\Artifact;
use App\Models\Thread;
use App\Models\VideoMetric;
use App\Models\YakTask;
use App\Services\PullRequestBodyUpdater;
use App\Services\VideoRenderer;
use App\Services\VideoThumbnailer;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('artifacts');
});

/** @param array<string, mixed> $attributes */
function mediaRawVideo(array $attributes = [], bool $hasStoryboard = true): Artifact
{
    $task = YakTask::factory()->success()->create(['repo' => 'acme/web', 'pr_url' => null, ...$attributes]);
    Storage::disk('artifacts')->put("{$task->id}/walkthrough.webm", 'webm-bytes');

    if ($hasStoryboard) {
        Storage::disk('artifacts')->put("{$task->id}/storyboard.json", '{"version":1,"plan":{},"events":[]}');
    }

    return Artifact::factory()->for($task, 'task')->create(['type' => 'video', 'role' => 'raw', 'filename' => 'walkthrough.webm', 'disk_path' => "{$task->id}/walkthrough.webm"]);
}

/** Fakes the renderer, which writes 2048 bytes, and the thumbnailer. */
function mediaFakeVideoRender(?float $duration = null, bool $isThumbnailFailing = false): void
{
    $renderer = test()->mock(VideoRenderer::class);
    $renderer->shouldReceive('render')->once()->andReturnUsing(function (string $webmPath, string $storyboardPath, string $outputPath): string {
        file_put_contents($outputPath, str_repeat('x', 2048));

        return $outputPath;
    });
    $renderer->shouldReceive('probeDurationSeconds')->andReturn($duration);

    $thumbnail = test()->mock(VideoThumbnailer::class)->shouldReceive('generate')->once();
    $isThumbnailFailing
        ? $thumbnail->andThrow(new RuntimeException('ffmpeg missing'))
        : $thumbnail->andReturnUsing(function (string $video, string $output): string {
            file_put_contents($output, 'jpg-bytes');

            return $output;
        });
}

function mediaRenderVideo(int $artifactId): void
{
    (new RenderVideoJob($artifactId))->handle(app(VideoRenderer::class));
}

it('renders a cut and a thumbnail, records the metric and publishes to the pull request', function (): void {
    $raw = mediaRawVideo(['thread_id' => Thread::factory()->create()->id, 'pr_url' => 'https://github.com/acme/web/pull/88']);
    mediaFakeVideoRender(duration: 42.5);
    $published = [];
    $this->mock(PullRequestBodyUpdater::class)->shouldReceive('setWalkthroughMedia')->once()
        ->andReturnUsing(function (string $repo, int $number, YakTask $task, ?string $imageUrl, float $duration) use (&$published): void {
            $published = [$repo, $number, $task->id, $imageUrl, $duration];
        });

    mediaRenderVideo($raw->id);

    $cut = Artifact::where('yak_task_id', $raw->yak_task_id)->cut()->sole();
    $thumbnail = Artifact::where('yak_task_id', $raw->yak_task_id)->thumbnail()->sole();
    $metric = VideoMetric::where('yak_task_id', $raw->yak_task_id)->sole();

    // Images in a pull request use the permanent route, never a signed link that expires.
    expect($published)->toBe(['acme/web', 88, $raw->yak_task_id, $thumbnail->publicUrl(), 42.5])
        ->and($published[3])->toContain('/artifacts/public/')->not->toContain('signature=')
        ->and($cut->role)->toBe('cut')
        ->and($thumbnail->role)->toBe('thumbnail')
        ->and($metric->status)->toBe(VideoMetric::STATUS_RENDERED)
        ->and($metric->output_bytes)->toBe(2048)
        ->and($metric->duration_seconds)->toBe(42.5)
        ->and($metric->artifact_id)->toBe($cut->id)
        ->and($metric->render_ms)->toBeGreaterThanOrEqual(0);
});

it('publishes without a thumbnail when generating it fails, also for a task without a thread', function (): void {
    $raw = mediaRawVideo(['thread_id' => null, 'pr_url' => 'https://github.com/acme/web/pull/99']);
    mediaFakeVideoRender(isThumbnailFailing: true);
    $this->mock(PullRequestBodyUpdater::class)->shouldReceive('setWalkthroughMedia')->once()
        ->withArgs(fn (string $repo, int $number, YakTask $task, ?string $imageUrl): bool => $number === 99 && $task->id === $raw->yak_task_id && $imageUrl === null);

    mediaRenderVideo($raw->id);

    expect(Artifact::where('yak_task_id', $raw->yak_task_id)->thumbnail()->count())->toBe(0);
});

it('completes the render when patching the pull request fails or there is no pull request', function (?string $pullRequestUrl): void {
    $raw = mediaRawVideo(['pr_url' => $pullRequestUrl]);
    mediaFakeVideoRender();
    $updater = $this->mock(PullRequestBodyUpdater::class);
    $pullRequestUrl === null
        ? $updater->shouldNotReceive('setWalkthroughMedia')
        : $updater->shouldReceive('setWalkthroughMedia')->once()->andThrow(new RuntimeException('GitHub rejected PATCH'));

    mediaRenderVideo($raw->id);

    expect(Artifact::where('yak_task_id', $raw->yak_task_id)->cut()->count())->toBe(1);
})->with([
    'patch fails' => ['https://github.com/acme/web/pull/77'],
    'no pull request' => [null],
]);

it('does nothing without a storyboard, an artifact or a video', function (string $case): void {
    $raw = mediaRawVideo(hasStoryboard: $case !== 'no storyboard');
    $id = match ($case) {
        'no storyboard' => $raw->id,
        'missing artifact' => 999_999,
        // Beside the storyboard, so only the artifact type can stop the render.
        'screenshot' => Artifact::factory()->for($raw->task, 'task')->create(['disk_path' => "{$raw->yak_task_id}/shot.png"])->id,
    };
    $this->mock(VideoRenderer::class)->shouldNotReceive('render');

    mediaRenderVideo($id);

    expect(Artifact::cut()->count())->toBe(0);
})->with(['no storyboard', 'missing artifact', 'screenshot']);

it('records a failed metric and rethrows when the render throws', function (): void {
    $raw = mediaRawVideo();
    $this->mock(VideoRenderer::class)->shouldReceive('render')->once()->andThrow(new RuntimeException('Remotion render failed (exit 1): boom'));

    expect(fn () => mediaRenderVideo($raw->id))->toThrow(RuntimeException::class, 'boom');

    $metric = VideoMetric::where('yak_task_id', $raw->yak_task_id)->sole();
    expect($metric->status)->toBe(VideoMetric::STATUS_FAILED)
        ->and($metric->error)->toContain('boom')
        ->and(Artifact::cut()->count())->toBe(0);
});

it('logs, notifies and marks the pull request when the render has failed for good', function (): void {
    Queue::fake();
    $raw = mediaRawVideo(['thread_id' => Thread::factory()->create()->id, 'repo' => 'web', 'pr_url' => 'https://github.com/acme/web/pull/42']);
    Log::shouldReceive('channel')->with('yak')->andReturnSelf();
    Log::shouldReceive('error')->once()->with('RenderVideoJob: render failed after retries', [
        'artifact' => $raw->id,
        'error' => 'copy(/app/video/public/x.webm): Failed to open stream: Permission denied',
    ]);
    $this->mock(PullRequestBodyUpdater::class)->shouldReceive('setWalkthroughUnavailable')->once()
        ->withArgs(fn (string $repo, int $number, YakTask $task): bool => $number === 42 && $task->id === $raw->yak_task_id);

    (new RenderVideoJob($raw->id))->failed(new ErrorException('copy(/app/video/public/x.webm): Failed to open stream: Permission denied'));

    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->task->id === $raw->yak_task_id
        && $job->type === NotificationType::Error
        && str_contains($job->message, 'walkthrough video')
        && str_contains($job->message, 'Permission denied')
        && str_contains($job->message, "yak:video:rerender --task={$raw->yak_task_id}"));
    expect(Artifact::cut()->count())->toBe(0)
        ->and(Artifact::where('yak_task_id', $raw->yak_task_id)->where('type', 'video')->count())->toBe(1);
});

it('notifies without patching anything when the failed task has no pull request', function (): void {
    Queue::fake();
    $raw = mediaRawVideo();
    $this->mock(PullRequestBodyUpdater::class)->shouldNotReceive('setWalkthroughUnavailable');

    (new RenderVideoJob($raw->id))->failed(new RuntimeException('x'));

    Queue::assertPushed(SendNotificationJob::class);
});
