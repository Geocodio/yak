<?php

namespace App\Jobs\Middleware;

use App\Models\YakTask;
use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Holds agent jobs back while a deploy is draining.
 *
 * The `yak:drain` command sets the cache flag before a container
 * recreate. While it settles one-shot tasks (reviews, repository setup),
 * whose agent runs inside the worker, the flag holds `one-shots` and only
 * jobs that are not a thread's wait: a thread's agent runs on its sandbox
 * runner, which outlives the recreate, so new thread work keeps starting.
 * For the last step before the recreate the flag holds `all` and every
 * job waits while the workers finish the jobs they already hold.
 *
 * Applied only to jobs on the `yak-claude` queue — short default-queue
 * jobs finish inside supervisord's stopwaitsecs window without help.
 */
class PausesDuringDrain
{
    public const CACHE_KEY = 'yak:draining';

    public const ONE_SHOTS = 'one-shots';

    public const ALL = 'all';

    public const RELEASE_DELAY_SECONDS = 60;

    /**
     * @param  Closure(object): void  $next
     */
    public function handle(object $job, Closure $next): void
    {
        if (self::holds($job) && method_exists($job, 'release')) {
            $job->release(self::RELEASE_DELAY_SECONDS);

            return;
        }

        $next($job);
    }

    /**
     * Any flag value other than `one-shots` holds every job, so a flag set by an older drain still pauses all of them.
     */
    private static function holds(object $job): bool
    {
        $phase = Cache::get(self::CACHE_KEY);

        if ($phase === null) {
            return false;
        }

        $task = $job->task ?? null;

        return $phase !== self::ONE_SHOTS || ! $task instanceof YakTask || $task->thread_id === null;
    }
}
