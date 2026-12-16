<?php

namespace App\Actions;

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\YakTask;

class StartSecondRound
{
    public function __construct(private readonly EnqueuePrReview $enqueuePrReview) {}

    /**
     * Starts a full review when the developer signals that fixes are ready:
     * the repository is at approval level 2 or higher, Yak's latest standing
     * review had findings, and the current head has not been reviewed yet.
     * The trigger is one of threads_resolved, comment or quiet_period.
     *
     * A `/yak review` comment also runs the review again when Yak's last review of the pull request stopped
     * before finishing, at any approval level. Only that comment does: a stopped review never starts again by
     * itself, so a usage limit that resets does not set off every stopped review at once.
     *
     * @param  array<string, mixed>  $pullRequest
     */
    public function handle(Repository $repository, array $pullRequest, string $trigger): bool
    {
        if (($pullRequest['state'] ?? 'open') !== 'open'
            || $this->enqueuePrReview->skipReason($repository, $pullRequest) !== null) {
            return false;
        }

        $prUrl = (string) $pullRequest['html_url'];

        if ($trigger === 'comment' && $this->lastReviewStopped($prUrl)) {
            return $this->enqueuePrReview->dispatch($repository, $pullRequest, 'full', null) !== null;
        }

        if ($repository->approvalLevel() < 2) {
            return false;
        }

        $latest = PrReview::query()
            ->where('pr_url', $prUrl)
            ->whereNull('dismissed_at')
            ->latest('id')
            ->first();

        if ($latest === null || ! $this->hadFindings($latest)) {
            return false;
        }

        $alreadyReviewed = PrReview::query()
            ->where('pr_url', $prUrl)
            ->where('commit_sha_reviewed', (string) $pullRequest['head']['sha'])
            ->exists();

        if ($alreadyReviewed) {
            return false;
        }

        return $this->enqueuePrReview->dispatch($repository, $pullRequest, 'full', null) !== null;
    }

    /**
     * Whether Yak's last review task for the pull request failed, so no review of it stands for that run.
     */
    private function lastReviewStopped(string $prUrl): bool
    {
        $status = YakTask::query()
            ->withoutGlobalScopes()
            ->where('mode', TaskMode::Review)
            ->where('pr_url', $prUrl)
            ->latest('id')
            ->value('status');

        return $status === TaskStatus::Failed;
    }

    /**
     * The review records how many findings it parsed, so findings that
     * landed outside the diff and have no comment row still count.
     */
    private function hadFindings(PrReview $review): bool
    {
        return (int) ($review->risk_assessment['findings_count'] ?? 0) > 0
            || $review->comments()->exists();
    }
}
