<?php

namespace App\Jobs\Middleware;

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Models\YakTask;
use Closure;

/**
 * Keeps a batch of new repositories from taking every `yak-claude` worker: while two other
 * repositories are being set up, a setup job goes back on the queue for a short while.
 *
 * Releasing costs nothing but a queue row (SetupYakJob::retryUntil governs how long a job may wait).
 */
class LimitsConcurrentSetups
{
    public const MAX_RUNNING = 2;

    public const RELEASE_DELAY_SECONDS = 20;

    /**
     * @param  Closure(object): void  $next
     */
    public function handle(object $job, Closure $next): void
    {
        $ownSlug = $job->task->repo ?? null;

        // ponytail: check-then-run without a lock, so two workers that look in the same instant can both start; a lock if that matters.
        // Running setup tasks, not `setup_status`: a re-run writes `pending` back while its template is rebuilt.
        $running = YakTask::query()->where('mode', TaskMode::Setup)->where('status', TaskStatus::Running)->where('repo', '!=', $ownSlug)->distinct()->count('repo');

        if ($running >= self::MAX_RUNNING && method_exists($job, 'release')) {
            $job->release(self::RELEASE_DELAY_SECONDS);

            return;
        }

        $next($job);
    }
}
