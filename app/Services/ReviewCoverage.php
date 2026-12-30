<?php

namespace App\Services;

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Models\PrReview;
use App\Models\PrReviewFinding;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\Threads\ThreadReviews;

/**
 * Which commits of a pull request Yak has read. A review covers its own range only when its deep part, if it had one,
 * is done, so the commits of a running, cancelled or failed deep review stay in the range of the next review.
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
            ->first(fn (PrReview $review): bool => $this->isRead($review, $baseRef));
    }

    /**
     * Whether the head needs no review of its own: Yak read this commit already, or the last review was clean and the
     * commits since only merge the default branch without a conflict, which this records on that review. A later review
     * that failed left the head without an answer. An automatic trigger asks; a review that a person asks for runs
     * whatever this says.
     *
     * @param  array<string, mixed>  $pullRequest
     */
    public function coversHead(Repository $repository, array $pullRequest): bool
    {
        $url = (string) ($pullRequest['html_url'] ?? '');
        $head = (string) ($pullRequest['head']['sha'] ?? '');
        $baseRef = (string) ($pullRequest['base']['ref'] ?? '');
        $read = $url === '' || $head === '' ? null : $this->latest($url, $baseRef);

        if ($read === null || $this->hasLastReviewFailed($url)) {
            return false;
        }

        if ($read->covers($head)) {
            return true;
        }

        if ($baseRef !== $repository->default_branch || ! $this->isClean($read)
            || ! app(DefaultBranchMerges::class)->areAllClean($repository, (string) ($read->merged_head_sha ?? $read->commit_sha_reviewed), $head)) {
            return false;
        }

        $read->update(['merged_head_sha' => $head]);

        return true;
    }

    private function hasLastReviewFailed(string $prUrl): bool
    {
        return YakTask::query()->withoutGlobalScopes()->where('mode', TaskMode::Review)->where('pr_url', $prUrl)->latest('id')->first()?->status === TaskStatus::Failed;
    }

    /** Whether the review stands, does not hold its approval for a review of the new head, and nothing but nits is open. */
    private function isClean(PrReview $review): bool
    {
        return $review->dismissed_at === null
            && array_intersect([ReviewApprovalPolicy::CHANGED_SINCE_REVIEW, ReviewApprovalPolicy::FORMER_CHANGED_SINCE_REVIEW], (array) ($review->risk_assessment['reasons'] ?? [])) === []
            && app(ThreadReviews::class)->openFindings((string) $review->pr_url)->every(fn (PrReviewFinding $finding): bool => $finding->isNit());
    }

    /**
     * Whether a review of this range, together with the finished reviews before it, read the whole pull request.
     */
    public function isWhole(string $prUrl, string $scope, ?string $incrementalBase, string $baseRef): bool
    {
        $reviews = PrReview::query()->withoutGlobalScopes()->where('pr_url', $prUrl)->latest('id')->get()
            ->filter(fn (PrReview $review): bool => $this->isRead($review, $baseRef))->values();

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

    private function isRead(PrReview $review, string $baseRef): bool
    {
        $deepStatus = $review->deep_review['status'] ?? null;
        $context = json_decode((string) YakTask::query()->withoutGlobalScopes()->whereKey($review->yak_task_id)->value('context'), true);
        $reviewedBaseRef = is_array($context) ? ($context['base_ref'] ?? null) : null;

        return ($deepStatus === null || $deepStatus === 'done')
            && ($review->pipeline['decision']['skip'] ?? null) !== 'planner_failed'
            && ($baseRef === '' || $reviewedBaseRef === null || $reviewedBaseRef === $baseRef);
    }
}
