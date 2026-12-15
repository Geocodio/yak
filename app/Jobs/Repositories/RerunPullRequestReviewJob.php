<?php

namespace App\Jobs\Repositories;

use App\Actions\EnqueuePrReview;
use App\Channels\GitHub\AppService;
use App\Exceptions\RepositoryActionRefused;
use App\Models\ActionRun;
use App\Models\Repository;

/**
 * Re-runs the review of one pull request from its review page.
 */
class RerunPullRequestReviewJob extends RepositoryActionJob
{
    public static function kind(int $number): string
    {
        return "rerun-review:{$number}";
    }

    public function __construct(int $actionRunId, public readonly int $number)
    {
        parent::__construct($actionRunId);
    }

    protected function perform(ActionRun $run, Repository $repository): array
    {
        $run->heartbeat("Loading pull request #{$this->number} from GitHub");

        $pullRequest = app(AppService::class)->getPullRequest((int) config('yak.channels.github.installation_id'), (string) $repository->slug, $this->number);

        if (! isset($pullRequest['head']['sha'])) {
            throw new RepositoryActionRefused('Failed to fetch PR from GitHub.');
        }

        $enqueuePrReview = app(EnqueuePrReview::class);
        $originSkipReason = $enqueuePrReview->originSkipReason($repository, $pullRequest);

        if ($originSkipReason !== null) {
            throw new RepositoryActionRefused("Yak will not review this pull request: {$originSkipReason}.");
        }

        if ($enqueuePrReview->dispatch($repository, $pullRequest, 'full') === null) {
            throw new RepositoryActionRefused('A review is already queued for this PR.');
        }

        return ['number' => $this->number, 'message' => 'Re-running review for this PR.'];
    }
}
