<?php

namespace App\Jobs\Threads;

use App\Channels\GitHub\AppService;
use App\Models\Repository;
use App\Models\ThreadRepository;
use App\Services\Threads\Reviews\ReviewLoop;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * "Review again" on a pull request: asks GitHub for the head and starts a review of it. A web request never waits for
 * GitHub, so this is the job behind the button. A review already queued for the head starts nothing,
 * and the loop goes on from there.
 */
class StartReviewOfHeadJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly string $pullRequestUrl)
    {
        $this->onQueue('yak-interactive');
    }

    public function handle(AppService $github, ReviewLoop $loop): void
    {
        $row = ThreadRepository::query()->where('pull_request_url', $this->pullRequestUrl)->where('pull_request_state', 'open')->orderBy('id')->first();
        $repository = $row === null ? null : Repository::query()->where('slug', $row->repo)->first();

        if ($row === null || $repository === null) {
            return;
        }

        $pullRequest = $github->getPullRequestOrFail((int) config('yak.channels.github.installation_id'), Repository::githubNameFor($row->repo), (int) $row->pull_request_number);

        if ($pullRequest !== null && ($pullRequest['state'] ?? null) === 'open' && isset($pullRequest['head']['sha'])) {
            $loop->startReview($repository, $pullRequest);
        }

        AdvanceReviewLoopJob::dispatch($this->pullRequestUrl);
    }
}
