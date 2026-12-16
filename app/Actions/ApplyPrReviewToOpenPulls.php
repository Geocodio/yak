<?php

namespace App\Actions;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Channels\GitHub\YakPullRequests;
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
        $skipsYaks = ! config('yak.pr_review.self_review_enabled');

        $prs = $github->listOpenPullRequests($installationId, $repository->github_full_name);

        $queued = 0;
        $alreadyReviewing = 0;
        $skipped = 0;

        foreach ($prs as $pr) {
            if ((bool) ($pr['draft'] ?? false) || ($skipsYaks && YakPullRequests::isYaks($repository->github_full_name, (int) ($pr['number'] ?? 0), (string) ($pr['user']['login'] ?? '')))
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

    /**
     * What happened to the open pull requests, in one sentence for the person who asked.
     *
     * @param  Outcome  $outcome
     */
    public static function sentence(array $outcome, string $fullName): string
    {
        ['queued' => $queued, 'alreadyReviewing' => $already, 'skipped' => $skipped, 'totalOpen' => $totalOpen] = $outcome;

        $queuedSentence = $queued === 1 ? 'Queued a review for 1 open PR.' : "Queued reviews for {$queued} open PRs.";

        return match (true) {
            $totalOpen === 0 => "{$fullName} has no open pull requests.",
            $queued > 0 && $already > 0 => "{$queuedSentence} {$already} more " . ($already === 1 ? 'is' : 'are') . ' already being reviewed.',
            $queued > 0 => $queuedSentence,
            $already > 0 => self::openPrs($already) . ($already === 1 ? ' is' : ' are') . ' already being reviewed. Nothing new to queue.',
            default => 'No PRs to review. ' . self::openPrs($skipped) . ($skipped === 1 ? ' is a draft, a fork or opened by Yak.' : ' are drafts, forks or opened by Yak.'),
        };
    }

    private static function openPrs(int $count): string
    {
        return $count === 1 ? '1 open PR' : "{$count} open PRs";
    }
}
