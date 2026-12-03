<?php

namespace App\Services\DeepReview;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Jobs\AddReviewGraphicsJob;
use App\Jobs\FinishFirstReviewStatusJob;
use App\Models\PrReview;
use App\Models\Repository;
use App\Services\ReviewGraphics\ReviewBodyComposer;
use App\Support\ReviewWording;
use Illuminate\Support\Facades\Log;

/**
 * Brings the status line that opens the first review up to date once the deep
 * review has posted or failed. Only that line changes: the rest of the body is
 * the copy Yak kept when it posted the review. A plain review is built again
 * from its stored state under the review's body lock, so the graphics it
 * already carries stay; when the lock is busy the edit is queued to run again
 * later, and when the deep review failed the first review is final and gets
 * its graphics next. `finish` is best effort and never throws.
 */
class FirstReviewStatus
{
    private const LOCK_WAIT_SECONDS = 10;

    private const RETRY_DELAY_SECONDS = 30;

    /**
     * @param  'posted'|'failed'  $state
     */
    public function finish(PrReview $review, Repository $repository, string $state): void
    {
        try {
            $review->refresh();

            if (! isset($review->graphics['first'])) {
                $this->editText($review, $repository, $state);

                return;
            }

            $isDone = false;

            try {
                $isDone = $this->finishPlain($review, $state);
            } finally {
                // A busy lock, a refused edit or an error: the same edit runs again later from the queue.
                if (! $isDone) {
                    FinishFirstReviewStatusJob::dispatch($review->id, $state)->delay(now()->addSeconds(self::RETRY_DELAY_SECONDS));
                }
            }
        } catch (\Throwable $exception) {
            Log::warning('Could not update the status line of the first review', ['review_id' => $review->id, 'error' => $exception->getMessage()]);
        }
    }

    /**
     * The edit of a plain first review under its body lock, then the graphics job when the deep review failed.
     * True when the line is written, now or before; false when GitHub refused the edit. Throws
     * `LockTimeoutException` when the lock stays busy.
     *
     * @param  'posted'|'failed'  $state
     */
    public function finishPlain(PrReview $review, string $state): bool
    {
        $isDone = (bool) ReviewBodyComposer::lock($review->id)->block(self::LOCK_WAIT_SECONDS, fn (): bool => $this->editPlain($review, $state));

        if ($isDone && $state === 'failed') {
            try {
                AddReviewGraphicsJob::dispatch($review->id, 'first');
            } catch (\Throwable $exception) {
                Log::warning('Could not queue the graphics of the first review', ['review_id' => $review->id, 'error' => $exception->getMessage()]);
            }
        }

        return $isDone;
    }

    /**
     * False only when GitHub refused the edit.
     *
     * @param  'posted'|'failed'  $state
     */
    private function editPlain(PrReview $review, string $state): bool
    {
        $review->refresh();
        $repository = Repository::where('slug', $review->repo)->first();
        $firstReviewId = $review->deep_review['fast_github_review_id'] ?? $review->github_review_id;

        if ($repository === null || $firstReviewId === null || ! isset($review->graphics['first']) || isset($review->deep_review['fast']['status_line'])) {
            return true;
        }

        $current = $review->deep_review;
        $deepReview = $current ?? [];
        $deepReview['fast']['status_line'] = $state;
        $review->deep_review = $deepReview;
        $body = (string) ReviewBodyComposer::compose($review, 'first');
        $review->deep_review = $current;

        if (! $this->update($review, $repository, (int) $firstReviewId, $body)) {
            return false;
        }

        $review->update(['deep_review' => $deepReview]);

        return true;
    }

    /**
     * The status edit of a review without stored graphics: the new line above the body Yak kept.
     *
     * @param  'posted'|'failed'  $state
     */
    private function editText(PrReview $review, Repository $repository, string $state): void
    {
        $body = $review->deep_review['fast']['body'] ?? null;
        $firstReviewId = $review->deep_review['fast_github_review_id'] ?? $review->github_review_id;

        if ($body === null || $firstReviewId === null || isset($review->deep_review['fast']['status_line'])) {
            return;
        }

        $newBody = ReviewWording::statusLine($state, $repository->settings()->reviewCommentStyle()) . "\n\n" . $body;

        if ($this->update($review, $repository, (int) $firstReviewId, $newBody)) {
            $deepReview = $review->deep_review ?? [];
            $deepReview['fast']['status_line'] = $state;
            $review->update(['deep_review' => $deepReview]);
        }
    }

    private function update(PrReview $review, Repository $repository, int $firstReviewId, string $body): bool
    {
        return app(GitHubAppService::class)->updatePullRequestReview(
            (int) config('yak.channels.github.installation_id'),
            $repository->github_full_name,
            (int) $review->pr_number,
            $firstReviewId,
            $body,
        );
    }
}
