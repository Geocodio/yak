<?php

namespace App\Services\ReviewTuning;

use App\Models\PrReview;
use App\Models\PrReviewFinding;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Support\PathMatcher;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * The issues a teammate raised that a Yak review had its chance to raise: a review thread that asks for a change, on a
 * file a Yak review covered before the teammate commented, where no Yak finding sits within a few lines. A thread asks
 * for a change when its review requested changes or its comment carries a code suggestion. Files the repository's path
 * filters leave out are not covered, so they are never a miss.
 */
final class ReviewTuningMisses
{
    /** How far from the teammate's line a Yak finding still counts as having raised the same thing. */
    private const LINE_SLACK = 5;

    /**
     * @param  list<string>  $repositories  repository slugs
     * @return Collection<int, PrTeammateReviewThread>
     */
    public function between(array $repositories, CarbonInterface $from, CarbonInterface $to): Collection
    {
        if ($repositories === []) {
            return new Collection;
        }

        $threads = PrTeammateReviewThread::query()
            ->whereIn('repo', $repositories)
            ->whereNotNull('file_path')
            ->whereNotNull('line_number')
            ->whereBetween('commented_at', [$from, $to])
            ->where(fn ($query) => $query->where('review_state', 'changes_requested')->orWhere('body', 'like', '%```suggestion%'))
            ->orderBy('id')
            ->get();

        if ($threads->isEmpty()) {
            return $threads;
        }

        $urls = $threads->pluck('pr_url')->unique()->all();
        $reviews = PrReview::query()->withoutGlobalScopes()->whereIn('pr_url', $urls)->whereNull('dismissed_at')->get()->groupBy('pr_url');
        $findings = PrReviewFinding::query()->whereIn('pr_url', $urls)->get()->groupBy('pr_url');
        $excludes = Repository::query()->whereIn('slug', $repositories)->get()->mapWithKeys(fn (Repository $repository): array => [$repository->slug => $repository->storedSettings()->reviewPathExcludes() ?? (array) config('yak.pr_review.default_path_excludes', [])]);

        return $threads->filter(function (PrTeammateReviewThread $thread) use ($reviews, $findings, $excludes): bool {
            $reviewedBefore = ($reviews->get($thread->pr_url) ?? new Collection)->contains(fn (PrReview $review): bool => ($review->submitted_at ?? $review->created_at)?->lt($thread->commented_at) === true);

            if (! $reviewedBefore || PathMatcher::matches((string) $thread->file_path, (array) ($excludes[$thread->repo] ?? []))) {
                return false;
            }

            $line = (int) $thread->line_number;

            return ! ($findings->get($thread->pr_url) ?? new Collection)->contains(fn (PrReviewFinding $finding): bool => $finding->file_path === $thread->file_path
                && $finding->line_number >= $line - self::LINE_SLACK
                && ($finding->start_line ?? $finding->line_number) <= $line + self::LINE_SLACK);
        })->values();
    }
}
