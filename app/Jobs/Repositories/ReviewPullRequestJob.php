<?php

namespace App\Jobs\Repositories;

use App\Actions\EnqueuePrReview;
use App\Channels\GitHub\AppService;
use App\Channels\GitHub\YakPullRequests;
use App\Exceptions\RepositoryActionRefused;
use App\Models\ActionRun;
use App\Models\Repository;
use Throwable;

/**
 * Requests a review of one open pull request from the approvals page.
 */
class ReviewPullRequestJob extends RepositoryActionJob
{
    public static function kind(int $number): string
    {
        return "review-pr:{$number}";
    }

    public function __construct(int $actionRunId, public readonly int $number)
    {
        parent::__construct($actionRunId);
    }

    protected function perform(ActionRun $run, Repository $repository): array
    {
        $number = $this->number;
        $github = app(AppService::class);
        $run->heartbeat("Loading pull request #{$number} from GitHub");

        try {
            $pullRequest = $github->getPullRequestOrFail((int) config('yak.channels.github.installation_id'), $repository->github_full_name, $number);
        } catch (Throwable $exception) {
            report($exception);
            $pullRequest = null;
        }

        if ($pullRequest === null) {
            throw new RepositoryActionRefused('Could not load the pull request from GitHub. Try again.');
        }

        $isReviewable = ($pullRequest['state'] ?? '') === 'open' && ! ($pullRequest['draft'] ?? true)
            && ! YakPullRequests::isYaks($repository->github_full_name, $number, (string) ($pullRequest['user']['login'] ?? ''));

        if (! $isReviewable) {
            throw new RepositoryActionRefused("Pull request #{$number} is not open for review.");
        }

        $enqueuePrReview = app(EnqueuePrReview::class);
        $skipReason = $enqueuePrReview->skipReason($repository, $pullRequest);

        if ($skipReason !== null) {
            throw new RepositoryActionRefused("Yak will not review pull request #{$number}: {$skipReason}.");
        }

        if ($enqueuePrReview->dispatch($repository, $pullRequest, 'full') === null) {
            throw new RepositoryActionRefused("A review of pull request #{$number} is already queued for this commit.");
        }

        return ['number' => $number, 'message' => "Review of pull request #{$number} requested."];
    }
}
