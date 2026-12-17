<?php

namespace App\Console\Commands;

use App\Jobs\RenderVideoJob;
use App\Jobs\RenderWalkthroughJob;
use App\Models\Artifact;
use App\Models\VideoMetric;
use App\Models\YakTask;
use App\Support\Tasks\VideoRenderStatus;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Finds walkthroughs that read "Rendering" while no render job is left to
 * finish them, and gets each one moving again or reports it.
 *
 * It acts only while the render queue is empty, pending, delayed and
 * reserved alike: then a render that is still owed has no job behind it,
 * whatever lost it (a dispatch that never landed, a job that returned
 * early, a reservation dropped from Redis). The first time, the render is
 * queued again and a `requeued` metric marks that. If it is lost again,
 * the job's own `failed()` records the failure, tells the task's channel
 * and updates the PR.
 */
#[Signature('yak:video:sweep-lost-renders')]
#[Description('Queue again, or report as failed, walkthrough renders that no queued job will finish')]
class SweepLostRendersCommand extends Command
{
    private const string RENDER_QUEUE = 'yak-render';

    /** Footage newer than this may still be on its way to the queue. */
    private const int GRACE_MINUTES = 10;

    /** Older footage is history: it is not swept, so old tasks never get a late notification. */
    private const int LOOKBACK_HOURS = 24;

    public function handle(): int
    {
        if (Queue::size(self::RENDER_QUEUE) > 0) {
            return self::SUCCESS;
        }

        $taskIds = Artifact::query()
            ->whereIn('role', ['raw', 'manifest'])
            ->whereBetween('created_at', [now()->subHours(self::LOOKBACK_HOURS), now()->subMinutes(self::GRACE_MINUTES)])
            ->distinct()
            ->pluck('yak_task_id');

        foreach (YakTask::query()->whereKey($taskIds)->get() as $task) {
            $this->sweep($task);
        }

        return self::SUCCESS;
    }

    private function sweep(YakTask $task): void
    {
        if (VideoRenderStatus::for($task)->state !== VideoRenderStatus::Rendering) {
            return;
        }

        $job = $this->renderJobFor($task);

        if ($job === null) {
            return;
        }

        $footageAt = Artifact::query()->where('yak_task_id', $task->id)->whereIn('role', ['raw', 'manifest'])->max('created_at');

        $alreadyRequeued = VideoMetric::query()
            ->where('yak_task_id', $task->id)
            ->where('status', VideoMetric::STATUS_REQUEUED)
            ->where('created_at', '>=', $footageAt)
            ->exists();

        if ($alreadyRequeued) {
            Log::channel('yak')->error('Walkthrough render lost twice; reporting it as failed', ['task_id' => $task->id]);
            $job->failed(new RuntimeException('The render stopped without finishing, also after it was started again.'));

            return;
        }

        VideoMetric::create([
            'yak_task_id' => $task->id,
            'status' => VideoMetric::STATUS_REQUEUED,
            'render_ms' => 0,
            'error' => 'No render job was left on the queue for this walkthrough.',
        ]);

        Log::channel('yak')->warning('Walkthrough render had no job left; queued it again', ['task_id' => $task->id]);
        dispatch($job);
        $this->line("Task #{$task->id}: render queued again");
    }

    /**
     * The job that renders this task's walkthrough, or null when no render
     * is owed: legacy footage without a storyboard is attached raw on purpose.
     */
    private function renderJobFor(YakTask $task): RenderWalkthroughJob|RenderVideoJob|null
    {
        if ($task->artifacts()->role('manifest')->exists()) {
            return new RenderWalkthroughJob($task->id);
        }

        $raw = $task->artifacts()->rawFootage()->latest('id')->first();

        if ($raw === null || ! Storage::disk('artifacts')->exists(dirname($raw->disk_path) . '/storyboard.json')) {
            return null;
        }

        return new RenderVideoJob($raw->id);
    }
}
