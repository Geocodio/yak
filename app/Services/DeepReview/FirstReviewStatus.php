<?php

namespace App\Services\DeepReview;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Jobs\AddReviewGraphicsJob;
use App\Models\PrReview;
use App\Models\Repository;
use App\Services\ReviewGraphics\ReviewBodyComposer;
use App\Support\ReviewWording;
use Illuminate\Support\Facades\Log;

/**
 * Brings the status line that opens the first review up to date once the deep
 * review has posted or failed. Only that line changes: the rest of the body is
 * the copy Yak kept when it posted the review. A plain review is built again
 * from its stored state, so the graphics it already carries stay, and when the
 * deep review failed the first review is final and gets its graphics next. The
 * edit takes the review's body lock, is best effort and never throws.
 */
class FirstReviewStatus
{
    private const LOCK_WAIT_SECONDS = 10;

    /**
     * @param  'posted'|'failed'  $state
     */
    public function finish(PrReview $review, Repository $repository, string $state): void
    {
        try {
            ReviewBodyComposer::lock($review->id)->block(self::LOCK_WAIT_SECONDS, fn () => $this->edit($review, $repository, $state));
        } catch (\Throwable $exception) {
            Log::warning('Could not update the status line of the first review', ['review_id' => $review->id, 'error' => $exception->getMessage()]);
        }

        if ($state === 'failed' && isset($review->graphics['first'])) {
            try {
                AddReviewGraphicsJob::dispatch($review->id, 'first');
            } catch (\Throwable $exception) {
                Log::warning('Could not queue the graphics of the first review', ['review_id' => $review->id, 'error' => $exception->getMessage()]);
            }
        }
    }

    /**
     * @param  'posted'|'failed'  $state
     */
    private function edit(PrReview $review, Repository $repository, string $state): void
    {
        $review->refresh();
        $body = $review->deep_review['fast']['body'] ?? null;
        $hasGraphics = isset($review->graphics['first']);
        $firstReviewId = $review->deep_review['fast_github_review_id'] ?? $review->github_review_id;

        if (($body === null && ! $hasGraphics) || $firstReviewId === null || isset($review->deep_review['fast']['status_line'])) {
            return;
        }

        $deepReview = $review->deep_review ?? [];
        $deepReview['fast']['status_line'] = $state;

        if ($hasGraphics) {
            $current = $review->deep_review;
            $review->deep_review = $deepReview;
            $newBody = (string) ReviewBodyComposer::compose($review, 'first');
            $review->deep_review = $current;
        } else {
            $newBody = ReviewWording::statusLine($state, $repository->settings()->reviewCommentStyle()) . "\n\n" . $body;
        }

        $isEdited = app(GitHubAppService::class)->updatePullRequestReview(
            (int) config('yak.channels.github.installation_id'),
            $repository->github_full_name,
            (int) $review->pr_number,
            (int) $firstReviewId,
            $newBody,
        );

        if ($isEdited) {
            $review->update(['deep_review' => $deepReview]);
        }
    }
}
