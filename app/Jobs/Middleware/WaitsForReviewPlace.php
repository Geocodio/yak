<?php

namespace App\Jobs\Middleware;

use App\Enums\TaskStatus;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\Sandboxes\SandboxPlacement;
use Closure;

/**
 * Sends a review back to the queue while no server has a place for it. It runs before the task is claimed and
 * before the repository is checked on GitHub, so a review can wait for hours without a request or a status change.
 *
 * It takes no place: two reviews can both pass, and SandboxPlacement::placeReview() decides under its lock.
 */
class WaitsForReviewPlace
{
    public const RELEASE_DELAY_SECONDS = 30;

    /**
     * @param  Closure(object): void  $next
     */
    public function handle(object $job, Closure $next): void
    {
        if ($this->mustWait($job->task ?? null) && method_exists($job, 'release')) {
            $job->release(self::RELEASE_DELAY_SECONDS);

            return;
        }

        $next($job);
    }

    /** A task that does not wait, such as a cancelled one, goes on: the claim drops its job. */
    private function mustWait(?YakTask $task): bool
    {
        if ($task === null || $task->status !== TaskStatus::Pending) {
            return false;
        }

        $repository = Repository::query()->where('slug', $task->repo)->first();

        return $repository !== null && ! rescue(fn (): bool => app(SandboxPlacement::class)->hasReviewPlace($task, $repository), true);
    }
}
