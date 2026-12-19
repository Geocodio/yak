<?php

namespace App\Services\ReviewFindings;

use App\DataTransferObjects\ReviewVote;
use App\Models\PrReviewComment;
use App\Models\PrReviewCommentReaction;
use App\Models\PrReviewFinding;
use App\Models\PrReviewRating;
use App\Models\User;
use App\Services\Threads\ThreadPageRevision;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * The thumbs on review findings. A thumb is a GitHub reaction on the finding's comment or a rating saved in Yak, and
 * Yak posts a rating as a reaction too, so the same person can show up twice. Every count here is one vote per person
 * and finding, the latest one.
 */
final class ReviewRatings
{
    /**
     * Saves the person's rating of a finding, replacing their earlier one. `github_status` says what the caller must
     * still do: `pending` means post the reaction as the person.
     */
    public function record(User $user, PrReviewFinding $finding, string $value, ?string $reason, ?string $note): PrReviewRating
    {
        $isDown = $value === 'down';
        $canPost = $finding->pr_review_comment_id !== null && $user->github_access_token !== null;

        $rating = PrReviewRating::query()->updateOrCreate(
            ['pr_review_finding_id' => $finding->id, 'user_id' => $user->id],
            [
                'github_login' => $user->github_login,
                'value' => $value,
                'reason' => $isDown && array_key_exists((string) $reason, PrReviewRating::REASONS) ? $reason : null,
                'note' => $isDown && filled($note) ? mb_substr(trim((string) $note), 0, 500) : null,
                'github_status' => $canPost ? 'pending' : 'yak_only',
            ],
        );

        $this->refreshComment($finding->comment);
        ThreadPageRevision::bumpForPullRequest($finding->pr_url);

        return $rating;
    }

    /**
     * @param  array<int, int|string>  $findingIds
     * @return Collection<int, ReviewVote>
     */
    public function votes(array $findingIds): Collection
    {
        if ($findingIds === []) {
            return new Collection;
        }

        $ratings = PrReviewRating::query()->whereIn('pr_review_finding_id', $findingIds)->get();
        $findingsByComment = PrReviewFinding::query()->whereIn('id', $findingIds)->whereNotNull('pr_review_comment_id')->pluck('id', 'pr_review_comment_id');
        // The reaction that Yak posted for a rating is the rating itself.
        $reactions = PrReviewCommentReaction::query()
            ->whereIn('pr_review_comment_id', $findingsByComment->keys())
            ->whereNotIn('github_reaction_id', $ratings->pluck('github_reaction_id')->filter()->all())
            ->get();
        $logins = $reactions->pluck('github_user_login')->map(fn (string $login): string => strtolower($login))->unique()->values();
        $usersByLogin = User::query()->whereRaw('lower(github_login) in (' . implode(',', array_fill(0, max(1, $logins->count()), '?')) . ')', $logins->all() ?: [''])->pluck('id', 'github_login')->mapWithKeys(fn (int $id, string $login): array => [strtolower($login) => $id]);

        $votes = [];

        foreach ($ratings as $rating) {
            $votes[] = new ReviewVote($rating->pr_review_finding_id, "user:{$rating->user_id}", $rating->value === 'up' ? 'up' : 'down', $rating->reason, $rating->updated_at ?? now());
        }

        foreach ($reactions as $reaction) {
            $login = strtolower($reaction->github_user_login);
            $userId = $usersByLogin->get($login);

            $votes[] = new ReviewVote(
                (int) $findingsByComment->get($reaction->pr_review_comment_id),
                $userId === null ? "github:{$login}" : "user:{$userId}",
                $reaction->content === '+1' ? 'up' : 'down',
                null,
                Carbon::make($reaction->reacted_at) ?? now(),
            );
        }

        // A person who rated in Yak and reacted on GitHub is one person: the later of the two stands, and a reason survives from the rating.
        usort($votes, fn (ReviewVote $a, ReviewVote $b): int => $a->at <=> $b->at);
        $latest = [];

        foreach ($votes as $vote) {
            $before = $latest[$vote->key()] ?? null;

            $latest[$vote->key()] = $vote->reason === null && $before !== null && $before->value === $vote->value ? $vote->withReason($before->reason) : $vote;
        }

        return new Collection(array_values($latest));
    }

    /**
     * @param  array<int, int|string>  $findingIds
     * @return array<int, array{up: int, down: int}> by finding id; a finding nobody rated is absent
     */
    public function tally(array $findingIds): array
    {
        $tally = [];

        foreach ($this->votes($findingIds) as $vote) {
            $tally[$vote->findingId] ??= ['up' => 0, 'down' => 0];
            $tally[$vote->findingId][$vote->value]++;
        }

        return $tally;
    }

    /**
     * Brings the counts on a comment row to the deduplicated ones. A comment that no finding row points at (older
     * data) keeps the GitHub counts the poll wrote.
     */
    public function refreshComment(?PrReviewComment $comment): void
    {
        if ($comment === null) {
            return;
        }

        $findingIds = PrReviewFinding::query()->where('pr_review_comment_id', $comment->id)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

        if ($findingIds === []) {
            return;
        }

        $tally = $this->tally($findingIds);

        $comment->update([
            'thumbs_up' => array_sum(array_column($tally, 'up')),
            'thumbs_down' => array_sum(array_column($tally, 'down')),
        ]);
    }
}
