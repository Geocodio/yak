<?php

namespace App\Console\Commands;

use App\Jobs\RenderVideoJob;
use App\Jobs\RenderWalkthroughJob;
use App\Jobs\Sandboxes\CopyTemplateToServerJob;
use App\Models\Artifact;
use App\Models\VideoMetric;
use App\Models\YakTask;
use App\Services\Threads\ThreadWalkthroughs;
use App\Support\Tasks\VideoRenderStatus;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Queue\RedisQueue;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Finds walkthroughs that read "Rendering" while no render job is left to
 * finish them, and gets each one moving again or reports it.
 *
 * A render reservation older than the render worker's timeout belongs to
 * a worker that died (killed at its timeout, or out of memory): it goes
 * back to the queue at once, so the job's next try or its `failed()` runs
 * now instead of after `retry_after` (2h10m).
 *
 * Otherwise it acts only while the render queue holds no render: then a render
 * that is still owed has no job behind it, whatever lost it (a dispatch
 * that never landed, a job that returned early). The first time, the
 * render is queued again and a `requeued` metric marks that. If it is
 * lost again, the job's own `failed()` records the failure, tells the
 * task's channel and updates the PR.
 */
#[Signature('yak:video:sweep-lost-renders')]
#[Description('Queue again, or report as failed, walkthrough renders that no queued job will finish')]
class SweepLostRendersCommand extends Command
{
    private const string RENDER_QUEUE = 'yak-render';

    /** The render worker's `--timeout` plus a margin: no live worker holds a render longer. */
    private const int RENDER_WORKER_TIMEOUT_SECONDS = 910;

    /** Footage newer than this may still be on its way to the queue. */
    private const int GRACE_MINUTES = 10;

    /** Older footage is history: it is not swept, so old tasks never get a late notification. */
    private const int LOOKBACK_HOURS = 24;

    /** One role per recording that a render is made from; the last is footage that a later walkthrough set aside. */
    private const array FOOTAGE_ROLES = ['raw', 'manifest', ThreadWalkthroughs::WAITING_ROLES['manifest']];

    public function handle(): int
    {
        if ($this->renderQueueBusy()) {
            return self::SUCCESS;
        }

        $taskIds = Artifact::query()
            ->whereIn('role', self::FOOTAGE_ROLES)
            ->whereBetween('created_at', [now()->subHours(self::LOOKBACK_HOURS), now()->subMinutes(self::GRACE_MINUTES)])
            ->distinct()
            ->pluck('yak_task_id');

        foreach (YakTask::query()->whereKey($taskIds)->get() as $task) {
            $this->sweep($task);
        }

        return self::SUCCESS;
    }

    /**
     * Whether a live render job is pending, delayed or running. Reservations
     * left by a dead worker are handed back to the queue first, so they
     * count as pending: their job runs again soon.
     */
    private function renderQueueBusy(): bool
    {
        $queue = Queue::connection();

        if (! $queue instanceof RedisQueue) {
            return Queue::size(self::RENDER_QUEUE) > 0;
        }

        $redis = $queue->getConnection();
        $key = 'queues:' . self::RENDER_QUEUE;
        $now = now()->getTimestamp();
        // A reservation's score is the time it was taken plus retry_after.
        $retryAfter = (int) config('queue.connections.' . $queue->getConnectionName() . '.retry_after', 90);
        $takenBeforeTimeout = $now + $retryAfter - self::RENDER_WORKER_TIMEOUT_SECONDS;

        foreach ($redis->zrangebyscore($key . ':reserved', '-inf', (string) $takenBeforeTimeout) as $payload) {
            $redis->zadd($key . ':reserved', $now - 1, $payload);
            Log::channel('yak')->warning('Handed a render its dead worker held back to the queue', ['payload' => mb_substr((string) $payload, 0, 300)]);
        }

        if (! $redis instanceof PhpRedisConnection) {
            return Queue::size(self::RENDER_QUEUE) > 0;
        }

        // Read at one moment, since a job moves between the three while it is taken or released.
        $payloads = $redis->transaction(function ($transaction) use ($key): void {
            $transaction->lrange($key, 0, -1);
            $transaction->zrange($key . ':delayed', 0, -1);
            $transaction->zrange($key . ':reserved', 0, -1);
        });

        if ($payloads === false) {
            return true;
        }

        // Copies of templates share the queue and can wait there for hours. They finish no render.
        return array_any(
            Arr::flatten($payloads),
            fn (string $payload): bool => data_get(json_decode($payload, true), 'displayName') !== CopyTemplateToServerJob::class,
        );
    }

    private function sweep(YakTask $task): void
    {
        $footageAt = Artifact::query()->where('yak_task_id', $task->id)->whereIn('role', self::FOOTAGE_ROLES)->max('created_at');

        if (! $this->isRenderOwed($task, (string) $footageAt)) {
            return;
        }

        $job = $this->renderJobFor($task);

        if ($job === null) {
            return;
        }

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
     * Footage set aside belongs to an earlier walkthrough, so the task's own status says nothing about it: its render
     * is owed until one failed.
     */
    private function isRenderOwed(YakTask $task, string $footageAt): bool
    {
        if (! $task->artifacts()->role(ThreadWalkthroughs::WAITING_ROLES['manifest'])->exists()) {
            return VideoRenderStatus::for($task)->state === VideoRenderStatus::Rendering;
        }

        return ! VideoMetric::query()->where('yak_task_id', $task->id)->where('status', VideoMetric::STATUS_FAILED)->where('created_at', '>=', $footageAt)->exists();
    }

    /**
     * The job that renders this task's walkthrough, or null when no render
     * is owed: legacy footage without a storyboard is attached raw on purpose.
     * Only a walkthrough has a script; a legacy storyboard has the role
     * `manifest` too, so that role does not tell the two apart.
     */
    private function renderJobFor(YakTask $task): RenderWalkthroughJob|RenderVideoJob|null
    {
        if ($task->artifacts()->whereIn('role', ['script', ThreadWalkthroughs::WAITING_ROLES['script']])->exists()) {
            return new RenderWalkthroughJob($task->id);
        }

        $raw = $task->artifacts()->rawFootage()->latest('id')->first();

        if ($raw === null || ! Storage::disk('artifacts')->exists(dirname($raw->disk_path) . '/storyboard.json')) {
            return null;
        }

        return new RenderVideoJob($raw->id);
    }
}
