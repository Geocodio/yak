<?php

namespace App\Jobs\Threads;

use App\Channels\GitHub\GitHubAsPerson;
use App\Exceptions\GitHubNeedsToken;
use App\Models\ActionRun;
use App\Models\PrReviewRating;
use App\Models\Repository;
use App\Services\ReviewFindings\ReviewRatings;
use App\Services\Threads\ThreadPageRevision;

/**
 * Posts a person's rating of a finding as a thumbs reaction on the finding's GitHub comment, as that person. The rating
 * stays in Yak whatever GitHub answers: the job only records on it whether GitHub took the reaction.
 */
class PostFindingReactionJob extends ThreadActionJob
{
    public function __construct(int $actionRunId, public readonly int $ratingId)
    {
        parent::__construct($actionRunId);
    }

    public static function kindFor(int $ratingId): string
    {
        return "rating.github:{$ratingId}";
    }

    protected function failureMessage(): string
    {
        return 'GitHub did not take the reaction.';
    }

    protected function perform(ActionRun $run): void
    {
        $rating = PrReviewRating::query()->with(['finding.comment', 'user'])->findOrFail($this->ratingId);
        $finding = $rating->finding;
        $user = $rating->user;
        $comment = $finding?->comment;

        if ($finding === null || $comment === null || $user === null) {
            $this->settle($rating, 'yak_only');

            return;
        }

        $github = app(GitHubAsPerson::class);
        $repoName = Repository::githubNameFor($finding->repo);
        $commentId = (int) $comment->github_comment_id;

        $run->heartbeat('Asking GitHub');

        // A rating flipped while GitHub was asked joins this run, so the thumb is set again until it matches.
        for ($round = 0; $round < 3; $round++) {
            $content = $rating->value === 'up' ? '+1' : '-1';

            try {
                // The person changed their mind: take the other thumb back first, so GitHub shows one.
                if ($rating->github_reaction_id !== null && $rating->github_reaction_content !== $content) {
                    $github->removeReviewCommentReaction($user, $repoName, $commentId, $rating->github_reaction_id);
                    $rating->forceFill(['github_reaction_id' => null, 'github_reaction_content' => null])->save();
                }

                $outcome = $github->reactToReviewComment($user, $repoName, $commentId, $content);
            } catch (GitHubNeedsToken) {
                $this->settle($rating, 'yak_only');
                $run->succeed(['outcome' => 'needs_token']);

                return;
            } catch (\Throwable $failure) {
                $this->settle($rating, 'failed');

                throw $failure;
            }

            if ($outcome['ok']) {
                $rating->forceFill(['github_reaction_id' => $outcome['id'], 'github_reaction_content' => $content])->save();
            }

            $latest = PrReviewRating::query()->whereKey($rating->id)->value('value');

            if (! $outcome['ok'] || $latest === null || $latest === $rating->value) {
                break;
            }

            $rating->value = $latest;
            $rating->syncOriginalAttribute('value');
        }

        $this->settle($rating, $outcome['ok'] ? 'posted' : 'failed');
        $run->succeed(['outcome' => $outcome['ok'] ? 'posted' : 'failed']);
    }

    private function settle(PrReviewRating $rating, string $status): void
    {
        $rating->forceFill(['github_status' => $status])->save();

        app(ReviewRatings::class)->refreshComment($rating->finding?->comment);

        if ($rating->finding !== null) {
            ThreadPageRevision::bumpForPullRequest($rating->finding->pr_url);
        }
    }
}
