<?php

namespace App\Actions;

use App\Jobs\Repositories\RerunPullRequestReviewJob;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\User;
use App\Services\Remote\ActionRuns;

/**
 * Queues a re-run of the review of one pull request. The job reads the pull request from GitHub; a second request
 * while one is pending joins it and queues nothing.
 */
class RequestPullRequestReview
{
    public function __invoke(Repository $repository, int $prNumber, ?User $by): ActionRun
    {
        return ActionRuns::startAndDispatch($repository, RerunPullRequestReviewJob::kind($prNumber), $by, fn (ActionRun $run) => RerunPullRequestReviewJob::dispatch($run->id, $prNumber));
    }
}
