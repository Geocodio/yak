<?php

namespace App\Actions;

use App\Models\PrReview;
use App\Models\Repository;

class StartSecondRound
{
    public function __construct(private readonly EnqueuePrReview $enqueuePrReview) {}

    /**
     * Starts a full review when the developer signals that fixes are ready:
     * the repository is at approval level 2 or higher, Yak's latest standing
     * review had findings, and the current head has not been reviewed yet.
     * The trigger is one of threads_resolved, comment or quiet_period.
     *
     * A `/yak review` comment reviews any head that has no review yet, at any approval level: the changes since
     * Yak's last review, or the whole pull request when none stands (for example after a review that stopped).
     * Only that comment does: a stopped review never starts again by itself, so a usage limit that resets does
     * not set off every stopped review at once.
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

        $alreadyReviewed = PrReview::query()
            ->where('pr_url', $prUrl)
            ->where('commit_sha_reviewed', (string) $pullRequest['head']['sha'])
            ->exists();

        if ($alreadyReviewed) {
            return false;
        }

        if ($trigger === 'comment') {
            return $this->enqueuePrReview->dispatchReReview($repository, $pullRequest) !== null;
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

        return $this->enqueuePrReview->dispatch($repository, $pullRequest, 'full', null) !== null;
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
