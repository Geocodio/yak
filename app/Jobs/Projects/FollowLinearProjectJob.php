<?php

namespace App\Jobs\Projects;

use App\Models\ThreadLinearIssue;
use App\Services\Projects\LinearProjectFollower;
use App\Services\Projects\LinearProjects;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Request;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use RuntimeException;

/**
 * Looks up in Linear which project a ticket is in now, and moves its thread along. An event of Linear can be late, so
 * it only says that there is something to look at.
 */
class FollowLinearProjectJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $maxExceptions = 1;

    public int $timeout = 60;

    public function __construct(public readonly int $threadLinearIssueId)
    {
        $this->onQueue('default');
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping((string) $this->threadLinearIssueId))->releaseAfter(5)->expireAfter(90)];
    }

    /** Queues a look for each thread that has the ticket, when the event says that its project changed. */
    public static function dispatchForWebhook(Request $request): void
    {
        if ($request->input('action') !== 'update' || ! array_key_exists('projectId', (array) $request->input('updatedFrom'))) {
            return;
        }

        ThreadLinearIssue::query()->where('linear_issue_id', (string) $request->input('data.id', ''))->pluck('id')
            ->each(fn (int $id) => self::dispatch($id));
    }

    public function handle(LinearProjectFollower $follower): void
    {
        $row = ThreadLinearIssue::query()->find($this->threadLinearIssueId);

        if ($row === null) {
            return;
        }

        try {
            $follower->look($row);
        } catch (RuntimeException $exception) {
            // The thread stays where it is, and the regular look at Linear catches up.
            LinearProjects::recordFailure();
            report($exception);
        }
    }
}
