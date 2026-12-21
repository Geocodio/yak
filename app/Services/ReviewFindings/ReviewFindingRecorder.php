<?php

namespace App\Services\ReviewFindings;

use App\DataTransferObjects\DeepReviewCandidate;
use App\DataTransferObjects\DeepReviewResult;
use App\DataTransferObjects\PlacedReviewComments;
use App\DataTransferObjects\ReviewFinding;
use App\Models\PrReview;
use App\Models\PrReviewCandidate;
use App\Models\PrReviewComment;
use App\Models\PrReviewFinding;
use App\Services\Threads\ThreadPageRevision;

/**
 * Stores every finding of a review round as a row, whatever became of it on GitHub: an inline comment, a line in the
 * review body, a nitpick, or a finding the cap cut and Yak never posted.
 */
class ReviewFindingRecorder
{
    /**
     * Stores the findings of the first (fast) review.
     *
     * @param  array<int, ReviewFinding>  $findings  every finding after the path excludes, in review order
     * @param  int  $postedCount  how many of them were posted: the rest were cut by the cap
     * @param  PlacedReviewComments  $placed  what became an inline comment; empty when GitHub rejected the inline comments
     * @param  list<PrReviewComment>  $comments  the stored comment of each inline finding, in the order of `$placed`
     */
    public function recordFast(PrReview $review, array $findings, int $postedCount, PlacedReviewComments $placed, array $comments): void
    {
        $positionByFinding = array_flip($placed->indexes);
        $round = $this->roundOf($review);

        $review->findings()->where('source', PrReviewFinding::SOURCE_FAST)->delete();

        foreach (array_values($findings) as $index => $finding) {
            $position = $positionByFinding[$index] ?? null;
            $suggestion = $position === null ? null : ($placed->suggestions[$position] ?? null);

            $placement = match (true) {
                $index >= $postedCount => PrReviewFinding::PLACEMENT_CAPPED,
                $position !== null => PrReviewFinding::PLACEMENT_INLINE,
                $finding->severity === 'consider' => PrReviewFinding::PLACEMENT_NITPICK,
                default => PrReviewFinding::PLACEMENT_BODY,
            };

            PrReviewFinding::create([
                ...$this->identity($review, $round),
                'source' => PrReviewFinding::SOURCE_FAST,
                'pr_review_comment_id' => $position === null ? null : ($comments[$position] ?? null)?->id,
                'finding_number' => $index < $postedCount ? $index + 1 : null,
                'file_path' => $finding->file,
                'start_line' => $suggestion?->startLine,
                'line_number' => $suggestion !== null ? $suggestion->line : $finding->line,
                'severity' => $finding->severity,
                'category' => $finding->category,
                'body' => $finding->body,
                'is_suggestion' => $suggestion !== null ? $suggestion->isSuggestion : str_contains($finding->body, '```suggestion'),
                'placement' => $placement,
                'repeats_finding_id' => $this->repeatedFindingId($review, $finding->repeatsCommentId),
            ]);
        }

        ThreadPageRevision::bumpForPullRequest($review->pr_url);
    }

    /**
     * The earlier finding of the same pull request that a comment id names, or null: an id that is not a comment of
     * this pull request names nothing.
     */
    private function repeatedFindingId(PrReview $review, ?int $commentId): ?int
    {
        if ($commentId === null) {
            return null;
        }

        if ($commentId < 0) {
            return PrReviewFinding::query()->where('pr_url', $review->pr_url)->whereKey(-$commentId)->value('id');
        }

        $comment = PrReviewComment::query()->where('github_comment_id', $commentId)->whereIn('pr_review_id', PrReview::query()->withoutGlobalScopes()->where('pr_url', $review->pr_url)->select('id'))->first();

        return $comment === null ? null : PrReviewFinding::query()->where('pr_url', $review->pr_url)->where('pr_review_comment_id', $comment->id)->value('id');
    }

    /**
     * Stores the findings the deep review raised, and withdraws the first review's findings it refuted.
     *
     * @param  array<int, string>  $placements  what became of each candidate: inline, body, question, capped, reply or none
     * @param  array<int, PrReviewCandidate>  $candidates  the stored candidate rows, by candidate index
     * @param  array<int, PrReviewComment>  $comments  the stored comment of each inline candidate, by candidate index
     * @param  list<int>  $withdrawnFastNumbers  the numbers of the first review's findings the deep review refuted
     */
    public function recordDeep(PrReview $review, DeepReviewResult $result, array $placements, array $candidates, array $comments, array $withdrawnFastNumbers): void
    {
        $round = $this->roundOf($review);

        $review->findings()->where('source', PrReviewFinding::SOURCE_DEEP)->delete();

        foreach ($result->candidates as $index => $candidate) {
            $placement = $this->deepPlacement($candidate, $placements[$index] ?? 'none');

            if ($placement === null) {
                continue;
            }

            $comment = $comments[$index] ?? null;
            $isQuestion = $candidate->outcome === 'unproven';

            PrReviewFinding::create([
                ...$this->identity($review, $round),
                'source' => PrReviewFinding::SOURCE_DEEP,
                'pr_review_comment_id' => $comment?->id,
                'pr_review_candidate_id' => ($candidates[$index] ?? null)?->id,
                'file_path' => $candidate->file,
                'line_number' => $comment === null ? $candidate->line : (int) $comment->line_number,
                'severity' => $isQuestion ? 'consider' : $candidate->severity,
                'category' => $candidate->category,
                'body' => $candidate->claim,
                'is_suggestion' => $comment !== null ? (bool) $comment->is_suggestion : ($candidate->suggestion !== null && $candidate->suggestion !== ''),
                'is_question' => $isQuestion,
                'placement' => $placement === PrReviewFinding::PLACEMENT_BODY && ! $isQuestion && $candidate->severity === 'consider'
                    ? PrReviewFinding::PLACEMENT_NITPICK
                    : $placement,
                'proof_status' => $candidate->outcome,
            ]);
        }

        if ($withdrawnFastNumbers !== []) {
            $review->findings()
                ->where('source', PrReviewFinding::SOURCE_FAST)
                ->whereIn('finding_number', $withdrawnFastNumbers)
                ->update(['resolution_status' => 'withdrawn']);
        }

        ThreadPageRevision::bumpForPullRequest($review->pr_url);
    }

    /**
     * Where a deep candidate's finding sits, or null when it is not a finding: the first review's own findings
     * are stored already, a refuted candidate was never raised, and one that was never placed is not feedback.
     */
    private function deepPlacement(DeepReviewCandidate $candidate, string $placement): ?string
    {
        if ($candidate->source !== 'specialist' || $candidate->outcome === 'refuted') {
            return null;
        }

        return match ($placement) {
            'inline' => PrReviewFinding::PLACEMENT_INLINE,
            'capped' => PrReviewFinding::PLACEMENT_CAPPED,
            'body', 'question' => PrReviewFinding::PLACEMENT_BODY,
            default => null,
        };
    }

    /**
     * @return array{pr_review_id: int, repo: string, pr_number: int, pr_url: string, round: int, review_scope: string}
     */
    private function identity(PrReview $review, int $round): array
    {
        return [
            'pr_review_id' => $review->id,
            'repo' => $review->repo,
            'pr_number' => $review->pr_number,
            'pr_url' => $review->pr_url,
            'round' => $round,
            'review_scope' => (string) $review->review_scope,
        ];
    }

    /**
     * The review's place in the pull request's history: its first review is round 1.
     */
    private function roundOf(PrReview $review): int
    {
        return PrReview::query()->where('pr_url', $review->pr_url)->where('id', '<=', $review->id)->count();
    }
}
