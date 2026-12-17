<?php

namespace App\Jobs\Concerns;

use App\Models\VideoMetric;
use App\Models\YakTask;
use App\Support\Tasks\VideoRenderStatus;
use Throwable;

/**
 * The small helpers both walkthrough render jobs need: how long an
 * attempt took, which pull request the task's URL points at, and the
 * failed metric that makes a lost render read as failed.
 */
trait RendersWalkthroughs
{
    /**
     * The PR number in a GitHub pull request URL, or null when the task
     * has no PR yet (or carries a URL in another shape).
     */
    protected function extractPrNumber(?string $prUrl): ?int
    {
        if ($prUrl === null || $prUrl === '') {
            return null;
        }

        if (preg_match('#/pull/(\d+)#', $prUrl, $matches) === 1) {
            return (int) $matches[1];
        }

        return null;
    }

    /** Milliseconds since an `hrtime(true)` reading. */
    protected function elapsedMs(int $startedAtNs): int
    {
        return (int) round((hrtime(true) - $startedAtNs) / 1_000_000);
    }

    /**
     * A render that ends in `failed()` must read as failed on the page. An
     * attempt that threw has written its failed metric already; one that was
     * killed, timed out or used up its tries on a dead worker has not.
     */
    protected function recordFailureUnlessShown(YakTask $task, Throwable $e): void
    {
        if (VideoRenderStatus::for($task)->state === VideoRenderStatus::Failed) {
            return;
        }

        VideoMetric::create([
            'yak_task_id' => $task->id,
            'status' => VideoMetric::STATUS_FAILED,
            'render_ms' => 0,
            'error' => mb_substr($e->getMessage(), -2000),
        ]);
    }
}
