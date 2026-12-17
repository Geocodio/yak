<?php

namespace App\Jobs;

use App\Enums\NotificationType;
use App\Jobs\Concerns\RendersWalkthroughs;
use App\Models\Artifact;
use App\Models\Repository;
use App\Models\VideoMetric;
use App\Models\YakTask;
use App\Services\PullRequestBodyUpdater;
use App\Services\VideoRenderer;
use App\Services\VideoThumbnailer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class RenderVideoJob implements ShouldQueue
{
    use Queueable;
    use RendersWalkthroughs;

    public int $tries = 2;

    public int $backoff = 30;

    public function __construct(public int $rawVideoArtifactId)
    {
        $this->onQueue('yak-render');
    }

    public function handle(VideoRenderer $renderer): void
    {
        // A throwing attempt keeps the request: the job is released for its
        // second try, and a repeat in between must not queue another render.
        // failed() clears it once the retries are used up.
        $this->render($renderer);
        $this->clearRenderRequest();
    }

    private function render(VideoRenderer $renderer): void
    {
        $raw = Artifact::find($this->rawVideoArtifactId);
        if (! $raw || $raw->type !== 'video') {
            Log::info('RenderVideoJob: raw video artifact missing or wrong type', [
                'id' => $this->rawVideoArtifactId,
            ]);

            return;
        }

        $disk = Storage::disk('artifacts');
        $taskDir = dirname($raw->disk_path);
        $storyboardDiskPath = "{$taskDir}/storyboard.json";

        if (! $disk->exists($storyboardDiskPath)) {
            Log::info('RenderVideoJob: no storyboard.json, falling back to raw webm attachment', [
                'task' => $raw->yak_task_id,
            ]);

            return;
        }

        $webmPath = $disk->path($raw->disk_path);
        $storyboardPath = $disk->path($storyboardDiskPath);
        $outputFilename = 'walkthrough.mp4';
        $outputDiskPath = "{$taskDir}/{$outputFilename}";
        $outputPath = $disk->path($outputDiskPath);

        if (! is_dir(dirname($outputPath))) {
            mkdir(dirname($outputPath), 0755, true);
        }

        $startedAt = hrtime(true);

        try {
            $renderer->render(
                webmPath: $webmPath,
                storyboardPath: $storyboardPath,
                outputPath: $outputPath,
            );
        } catch (Throwable $e) {
            VideoMetric::create([
                'yak_task_id' => $raw->yak_task_id,
                'status' => VideoMetric::STATUS_FAILED,
                'render_ms' => $this->elapsedMs($startedAt),
                'error' => mb_substr($e->getMessage(), -2000),
            ]);

            Log::warning('RenderVideoJob: Remotion render failed', [
                'task' => $raw->yak_task_id,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }

        $cutArtifact = Artifact::create([
            'yak_task_id' => $raw->yak_task_id,
            'type' => 'video_cut',
            'role' => 'cut',
            'filename' => $outputFilename,
            'disk_path' => $outputDiskPath,
            'size_bytes' => file_exists($outputPath) ? filesize($outputPath) : 0,
        ]);

        $durationSeconds = $renderer->probeDurationSeconds($outputPath);

        VideoMetric::create([
            'yak_task_id' => $raw->yak_task_id,
            'artifact_id' => $cutArtifact->id,
            'status' => VideoMetric::STATUS_RENDERED,
            'render_ms' => $this->elapsedMs($startedAt),
            'output_bytes' => $cutArtifact->size_bytes,
            'duration_seconds' => $durationSeconds,
        ]);

        $thumbnailArtifact = $this->renderThumbnail($raw, $outputPath, $taskDir);

        $this->publishWalkthrough($raw->task, $cutArtifact, $thumbnailArtifact, (float) $durationSeconds);
    }

    /**
     * Extract a poster frame from the rendered mp4 with a play-button
     * overlay so GitHub can embed a clickable thumbnail in the PR body.
     * Failures are logged and swallowed — the mp4 itself is still linked
     * textually, so a broken thumbnail shouldn't fail the whole job.
     */
    private function renderThumbnail(Artifact $raw, string $videoPath, string $taskDir): ?Artifact
    {
        $thumbnailFilename = 'walkthrough-thumbnail.jpg';
        $thumbnailDiskPath = "{$taskDir}/{$thumbnailFilename}";
        $thumbnailPath = Storage::disk('artifacts')->path($thumbnailDiskPath);

        try {
            app(VideoThumbnailer::class)->generate($videoPath, $thumbnailPath);
        } catch (Throwable $e) {
            Log::channel('yak')->warning('RenderVideoJob: thumbnail generation failed', [
                'task_id' => $raw->yak_task_id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        return Artifact::create([
            'yak_task_id' => $raw->yak_task_id,
            'type' => 'video_thumbnail',
            'role' => 'thumbnail',
            'filename' => $thumbnailFilename,
            'disk_path' => $thumbnailDiskPath,
            'size_bytes' => file_exists($thumbnailPath) ? filesize($thumbnailPath) : 0,
        ]);
    }

    /**
     * Swap the PR body's raw-webm fallback link for the rendered
     * walkthrough. If the PR was opened while the render was still in
     * flight, the body points at the raw webm; this upgrades it to the
     * polished mp4. Failures patching GitHub are logged but not re-thrown
     * — the render itself succeeded, so we don't retry the whole job just
     * because GitHub rejected the PATCH.
     */
    private function publishWalkthrough(
        ?YakTask $task,
        Artifact $cutArtifact,
        ?Artifact $thumbnailArtifact,
        float $durationSeconds,
    ): void {
        if ($task === null) {
            return;
        }

        $prNumber = $this->extractPrNumber($task->pr_url);

        if ($prNumber === null || $task->repo === '') {
            return;
        }

        try {
            app(PullRequestBodyUpdater::class)->setWalkthroughMedia(
                repoFullName: Repository::githubNameFor((string) $task->repo),
                prNumber: $prNumber,
                task: $task,
                imageUrl: $thumbnailArtifact?->publicUrl() ?? $thumbnailArtifact?->signedUrl(),
                durationSeconds: $durationSeconds,
            );
        } catch (Throwable $e) {
            Log::channel('yak')->warning('RenderVideoJob: failed to publish walkthrough to PR body', [
                'task_id' => $task->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Retries are exhausted: say so where people will see it. The task's
     * notification channel gets an Error, and the PR's video line is
     * replaced so it never keeps a stale placeholder or raw-webm link.
     * Nothing here throws — the render is already lost.
     */
    public function failed(Throwable $e): void
    {
        Log::channel('yak')->error('RenderVideoJob: render failed after retries', [
            'artifact' => $this->rawVideoArtifactId,
            'error' => $e->getMessage(),
        ]);

        $this->clearRenderRequest();

        $task = Artifact::find($this->rawVideoArtifactId)?->task;
        if ($task === null) {
            return;
        }

        $this->recordFailureUnlessShown($task, $e);

        $reason = mb_substr($e->getMessage(), -300);

        try {
            SendNotificationJob::dispatch(
                $task,
                NotificationType::Error,
                $task->source === 'github' && Repository::isPublicByName((string) $task->repo)
                    ? 'The walkthrough video for this task could not be rendered. The PR is unaffected.'
                    : "The walkthrough video for this task could not be rendered ({$reason}). The PR is unaffected; once the cause is fixed, re-run it with `php artisan yak:video:rerender --task={$task->id}`.",
            );
        } catch (Throwable $notifyError) {
            Log::channel('yak')->warning('RenderVideoJob: failed to queue failure notification', ['task_id' => $task->id, 'error' => $notifyError->getMessage()]);
        }

        $prNumber = $this->extractPrNumber($task->pr_url);
        if ($prNumber === null || $task->repo === '') {
            return;
        }

        try {
            app(PullRequestBodyUpdater::class)->setWalkthroughUnavailable(
                repoFullName: Repository::githubNameFor((string) $task->repo),
                prNumber: $prNumber,
                task: $task,
            );
        } catch (Throwable $patchError) {
            Log::channel('yak')->warning('RenderVideoJob: failed to mark walkthrough unavailable on PR', ['task_id' => $task->id, 'error' => $patchError->getMessage()]);
        }
    }

    /**
     * The request record lives only while a render is queued or running, so a
     * repeated Retry render in that time starts nothing.
     */
    private function clearRenderRequest(): void
    {
        Artifact::query()->whereKey($this->rawVideoArtifactId)->update(['render_requested_at' => null]);
    }
}
