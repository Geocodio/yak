<?php

namespace App\Jobs\Threads;

use App\Channels\GitHub\AppService;
use App\Enums\ReviewSkipCode;
use App\Models\Repository;
use App\Models\ThreadRepository;
use App\Services\Threads\PullRequests\PullRequestFacts;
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

    public function handle(AppService $github, ReviewLoop $loop, PullRequestFacts $facts): void
    {
        $row = $loop->rowOf($this->pullRequestUrl);
        $repository = $row === null ? null : Repository::query()->where('slug', $row->repo)->first();

        if ($row === null || $repository === null) {
            return;
        }

        $pullRequest = $github->getPullRequestOrFail((int) config('yak.channels.github.installation_id'), Repository::githubNameFor($row->repo), (int) $row->pull_request_number);

        if ($pullRequest !== null && ($pullRequest['state'] ?? null) === 'open' && isset($pullRequest['head']['sha'])) {
            $facts->recordPullRequest($pullRequest, Repository::githubNameFor($row->repo));

            // A person may ask for a review of a draft, and then Yak also checks its fixes there until it is ready for review.
            if (($pullRequest['draft'] ?? false) === true) {
                ThreadRepository::query()->where('pull_request_url', $this->pullRequestUrl)->update(['review_bypass' => ReviewSkipCode::Draft->value]);
            }

            $loop->startReview($repository, $pullRequest, isAskedByPerson: true);
        }

        AdvanceReviewLoopJob::dispatch($this->pullRequestUrl);
    }
}
