<?php

namespace App\Services;

use App\Models\PrReview;
use App\Models\YakTask;

/**
 * Which commits of a pull request Yak has read. A review covers its own range only when its deep part, if it had one,
 * was not cut short, so the commits of a cancelled or failed deep review stay in the range of the next review.
 */
class ReviewCoverage
{
    /**
     * The newest review whose commit is fully read, or null when the next review has to read the whole pull request.
     * A withdrawn or replaced review still read its commits. One against another base branch read another change.
     */
    public function latest(string $prUrl, string $baseRef): ?PrReview
    {
        return PrReview::query()->withoutGlobalScopes()->where('pr_url', $prUrl)->latest('id')->get()
            ->first(fn (PrReview $review): bool => $this->isRead($review, $baseRef, ['done', 'running']));
    }

    /**
     * Whether a review of this range, together with the finished reviews before it, read the whole pull request.
     */
    public function isWhole(string $prUrl, string $scope, ?string $incrementalBase, string $baseRef): bool
    {
        $reviews = PrReview::query()->withoutGlobalScopes()->where('pr_url', $prUrl)->latest('id')->get()
            ->filter(fn (PrReview $review): bool => $this->isRead($review, $baseRef, ['done']))->values();

        foreach ($reviews as $review) {
            if ($scope === 'full') {
                return true;
            }

            if ($review->commit_sha_reviewed === $incrementalBase) {
                [$scope, $incrementalBase] = [$review->review_scope, $review->incremental_base_sha];
            }
        }

        return $scope === 'full';
    }

    /**
     * @param  list<string>  $deepStatuses  the states of a deep review that count as read
     */
    private function isRead(PrReview $review, string $baseRef, array $deepStatuses): bool
    {
        $deepStatus = $review->deep_review['status'] ?? null;
        $context = json_decode((string) YakTask::query()->withoutGlobalScopes()->whereKey($review->yak_task_id)->value('context'), true);
        $reviewedBaseRef = is_array($context) ? ($context['base_ref'] ?? null) : null;

        return ($deepStatus === null || in_array($deepStatus, $deepStatuses, true))
            && ($review->pipeline['decision']['skip'] ?? null) !== 'planner_failed'
            && ($baseRef === '' || $reviewedBaseRef === null || $reviewedBaseRef === $baseRef);
    }
}
