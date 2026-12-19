<?php

namespace App\Http\Resources;

use App\Models\PrReviewFinding;
use App\Models\PrReviewRating;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * What a page knows of the signed-in person's rating of one finding. The array shape is the source of truth for
 * `FindingRating` in `resources/js/types/reviews.ts`. `postsToGitHub` is false when a rating can only be saved in Yak:
 * the finding has no GitHub comment, or the person has not linked GitHub.
 *
 * @phpstan-type FindingRating array{value: 'up'|'down'|null, reason: ?string, note: ?string, github: 'pending'|'posted'|'failed'|'yak_only'|null, postsToGitHub: bool}
 */
final class FindingRatingData
{
    /**
     * @param  Collection<int, PrReviewRating>|null  $ratings  the viewer's ratings keyed by finding id
     * @return FindingRating
     */
    public static function for(PrReviewFinding $finding, ?User $viewer, ?Collection $ratings): array
    {
        $rating = $ratings?->get($finding->id);

        return [
            'value' => $rating === null ? null : ($rating->value === 'up' ? 'up' : 'down'),
            'reason' => $rating?->reason,
            'note' => $rating?->note,
            'github' => $rating === null ? null : self::status($rating),
            'postsToGitHub' => $finding->pr_review_comment_id !== null && $viewer?->github_access_token !== null,
        ];
    }

    /**
     * @param  array<int, int|string>  $findingIds
     * @return Collection<int, PrReviewRating>
     */
    public static function ratingsOf(?User $viewer, array $findingIds): Collection
    {
        return $viewer === null || $findingIds === []
            ? new Collection
            : PrReviewRating::query()->where('user_id', $viewer->id)->whereIn('pr_review_finding_id', $findingIds)->get()->keyBy('pr_review_finding_id');
    }

    /**
     * A post that has been pending for longer than its job can run counts as failed, so the person can retry.
     *
     * @return 'pending'|'posted'|'failed'|'yak_only'
     */
    private static function status(PrReviewRating $rating): string
    {
        $isStale = $rating->github_status === 'pending' && $rating->updated_at !== null && $rating->updated_at->lt(now()->subSeconds(150));

        return match (true) {
            $isStale, $rating->github_status === 'failed' => 'failed',
            $rating->github_status === 'pending' => 'pending',
            $rating->github_status === 'posted' => 'posted',
            default => 'yak_only',
        };
    }
}
