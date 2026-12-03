<?php

namespace App\Services\DeepReview;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Models\PrReview;
use App\Models\Repository;
use App\Support\ReviewWording;
use Illuminate\Support\Facades\Log;

/**
 * Brings the status line that opens the first review up to date once the deep
 * review has posted or failed. Only that line changes: the rest of the body is
 * the copy Yak kept when it posted the review. The edit is best effort and
 * never throws.
 */
class FirstReviewStatus
{
    /**
     * @param  'posted'|'failed'  $state
     */
    public function finish(PrReview $review, Repository $repository, string $state): void
    {
        try {
            $review->refresh();
            $body = $review->deep_review['fast']['body'] ?? null;
            $firstReviewId = $review->deep_review['fast_github_review_id'] ?? $review->github_review_id;

            if ($body === null || $firstReviewId === null || isset($review->deep_review['fast']['status_line'])) {
                return;
            }

            $isEdited = app(GitHubAppService::class)->updatePullRequestReview(
                (int) config('yak.channels.github.installation_id'),
                $repository->github_full_name,
                (int) $review->pr_number,
                (int) $firstReviewId,
                ReviewWording::statusLine($state, $repository->settings()->reviewCommentStyle()) . "\n\n" . $body,
            );

            if ($isEdited) {
                $deepReview = $review->deep_review ?? [];
                $deepReview['fast']['status_line'] = $state;
                $review->update(['deep_review' => $deepReview]);
            }
        } catch (\Throwable $exception) {
            Log::warning('Could not update the status line of the first review', ['review_id' => $review->id, 'error' => $exception->getMessage()]);
        }
    }
}
