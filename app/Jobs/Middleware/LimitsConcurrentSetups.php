<?php

namespace App\Jobs\Middleware;

use App\Models\Repository;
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
        $running = Repository::query()->where('setup_status', 'running')->where('slug', '!=', $ownSlug)->count();

        if ($running >= self::MAX_RUNNING && method_exists($job, 'release')) {
            $job->release(self::RELEASE_DELAY_SECONDS);

            return;
        }

        $next($job);
    }
}
