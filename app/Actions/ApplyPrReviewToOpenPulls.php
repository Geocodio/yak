<?php

namespace App\Actions;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Models\Repository;

/**
 * Queues a review for each open pull request that needs one and reports what happened to the open pull requests.
 *
 * @phpstan-type Outcome array{queued: int, alreadyReviewing: int, skipped: int, totalOpen: int}
 */
class ApplyPrReviewToOpenPulls
{
    /**
     * `skipped` counts drafts, pull requests opened by Yak, pull requests from forks and pull requests from people who may not start Yak; `alreadyReviewing` counts those that have a review queued or running at the same head.
     *
     * @return Outcome
     */
    public function __invoke(Repository $repository): array
    {
        $installationId = (int) config('yak.channels.github.installation_id');
        $github = app(GitHubAppService::class);
        $yakBot = config('yak.pr_review.self_review_enabled') ? null : $github->appBotLogin();

        $prs = $github->listOpenPullRequests($installationId, $repository->github_full_name);

        $queued = 0;
        $alreadyReviewing = 0;
        $skipped = 0;

        foreach ($prs as $pr) {
            if ((bool) ($pr['draft'] ?? false) || (string) ($pr['user']['login'] ?? '') === $yakBot
                || app(EnqueuePrReview::class)->originSkipReason($repository, $pr) !== null) {
                $skipped++;

                continue;
            }

            $task = app(EnqueuePrReview::class)->dispatch($repository, $pr, 'full');

            if ($task === null) {
                $alreadyReviewing++;
            } else {
                $queued++;
            }
        }

        return ['queued' => $queued, 'alreadyReviewing' => $alreadyReviewing, 'skipped' => $skipped, 'totalOpen' => count($prs)];
    }
}
