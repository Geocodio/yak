<?php

namespace App\Jobs\Repositories;

use App\Actions\ApplyPrReviewToOpenPulls;
use App\Exceptions\RepositoryActionRefused;
use App\Models\ActionRun;
use App\Models\Repository;
use Throwable;

/**
 * Queues a review for every open pull request of the repository that needs one.
 */
class ReviewOpenPullRequestsJob extends RepositoryActionJob
{
    public const KIND = 'review-open-prs';

    protected function perform(ActionRun $run, Repository $repository): array
    {
        $run->heartbeat('Listing open pull requests');

        try {
            $outcome = app(ApplyPrReviewToOpenPulls::class)($repository);
        } catch (Throwable $exception) {
            report($exception);

            throw new RepositoryActionRefused('Could not list open pull requests on GitHub. Try again.', previous: $exception);
        }

        $isBusy = $outcome['queued'] + $outcome['alreadyReviewing'] > 0;

        return [
            ...$outcome,
            'message' => ApplyPrReviewToOpenPulls::sentence($outcome, (string) $repository->github_full_name),
            'link' => $isBusy ? ['label' => 'See reviews in progress', 'href' => route('pr-reviews', ['repo' => $repository->slug])] : null,
        ];
    }
}
