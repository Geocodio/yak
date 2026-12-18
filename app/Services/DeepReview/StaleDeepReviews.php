<?php

namespace App\Services\DeepReview;

use App\Jobs\FinishFirstReviewStatusJob;
use App\Models\PrReview;
use App\Models\PrReviewCandidate;
use App\Models\YakTask;

/**
 * A deep review belongs to the commit it was planned on. When a newer review round starts for the pull request, a deep
 * review of an older commit that has not started (pending, or held until the usage window resets) is cancelled, so it
 * never posts against a stale commit, and its first review's status line says it stands alone. What an earlier deep review proved goes to the new round as hints.
 */
class StaleDeepReviews
{
    private const MAX_HINTS = 10;

    /**
     * Cancels the pending or held deep reviews of the pull request's older commits and completes their check runs
     * as neutral.
     */
    public function cancelOlderThan(string $prUrl, string $headSha): int
    {
        $cancelled = 0;

        PrReview::query()
            ->where('pr_url', $prUrl)
            ->where('commit_sha_reviewed', '!=', $headSha)
            ->with('task')
            ->each(function (PrReview $review) use (&$cancelled): void {
                if (($review->deep_review['status'] ?? null) !== 'pending') {
                    return;
                }

                $review->update(['deep_review' => [
                    ...$review->deep_review,
                    'status' => 'cancelled',
                    'cancelled_reason' => 'A newer review round started.',
                    'held' => null,
                ]]);

                if ($review->task instanceof YakTask) {
                    app(ReviewCheck::class)->superseded($review->task);
                }

                // The first review still says a deeper review is coming; it now stands alone.
                FinishFirstReviewStatusJob::dispatch($review->id, 'failed');

                $cancelled++;
            });

        return $cancelled;
    }

    /**
     * The reproduced or traced candidates of the latest earlier deep review that has any, for the new round's prompt.
     *
     * @return list<array{file: string, line: int, severity: string, outcome: string, claim: string}>
     */
    public function hints(string $prUrl, string $headSha): array
    {
        $latest = PrReviewCandidate::query()
            ->whereIn('outcome', ['reproduced', 'traced'])
            ->whereHas('review', fn ($review) => $review->where('pr_url', $prUrl)->where('commit_sha_reviewed', '!=', $headSha))
            ->latest('pr_review_id')
            ->value('pr_review_id');

        if ($latest === null) {
            return [];
        }

        $candidates = PrReviewCandidate::query()
            ->where('pr_review_id', $latest)
            ->whereIn('outcome', ['reproduced', 'traced'])
            ->orderBy('id')
            ->limit(self::MAX_HINTS)
            ->get()
            ->map(fn (PrReviewCandidate $candidate): array => [
                'file' => (string) $candidate->file_path,
                'line' => (int) $candidate->line_number,
                'severity' => (string) $candidate->severity,
                'outcome' => (string) $candidate->outcome,
                'claim' => (string) $candidate->claim,
            ])
            ->all();

        return array_values($candidates);
    }
}
