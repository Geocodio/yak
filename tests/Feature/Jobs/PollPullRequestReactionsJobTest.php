<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Channels\GitHub\PollPullRequestReactionsJob;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\PrReviewCommentReaction;

beforeEach(function () {
    config()->set('yak.channels.github.installation_id', 12345);
    config()->set('yak.pr_review.reaction_poll_window_days', 30);
});

it('stores the thumbs of each comment, drops the ones GitHub no longer has and counts them', function () {
    $review = PrReview::factory()->create(['repo' => 'acme/api']);
    $comment = PrReviewComment::factory()->create(['pr_review_id' => $review->id, 'github_comment_id' => 555, 'thumbs_up' => 0, 'thumbs_down' => 0]);
    PrReviewCommentReaction::create(['pr_review_comment_id' => $comment->id, 'github_reaction_id' => 99, 'github_user_login' => 'stale', 'github_user_id' => 100, 'content' => '+1', 'reacted_at' => now()]);
    $reaction = fn (int $id, string $content): array => ['id' => $id, 'user' => ['login' => "person-{$id}", 'id' => $id], 'content' => $content, 'created_at' => '2026-04-17T00:00:00Z'];
    $github = mock(GitHubAppService::class);
    $github->shouldReceive('listCommentReactions')->once()->with(12345, 'acme/api', 555)
        ->andReturn([$reaction(1, '+1'), $reaction(2, '+1'), $reaction(3, '-1'), $reaction(4, 'laugh')]);

    (new PollPullRequestReactionsJob)->handle($github);

    expect($comment->fresh())->thumbs_up->toBe(2)->thumbs_down->toBe(1)
        ->and($comment->fresh()->last_polled_at?->toIso8601String())->toBe(now()->toIso8601String())
        ->and(PrReviewCommentReaction::orderBy('github_reaction_id')->pluck('github_reaction_id')->all())->toBe([1, 2, 3]);
});

it('polls comments of pull requests that are open or closed inside the window', function (?int $closedDaysAgo, bool $isPolled) {
    $review = PrReview::factory()->create(['repo' => 'acme/api', 'pr_closed_at' => $closedDaysAgo === null ? null : now()->subDays($closedDaysAgo)]);
    PrReviewComment::factory()->create(['pr_review_id' => $review->id, 'github_comment_id' => 1000]);
    $github = mock(GitHubAppService::class);
    $github->shouldReceive('listCommentReactions')->times($isPolled ? 1 : 0)->andReturn([]);

    (new PollPullRequestReactionsJob)->handle($github);
})->with([
    'open' => [null, true],
    'closed 30 days ago' => [30, true],
    'closed 31 days ago' => [31, false],
]);

it('counts a comment back to zero when GitHub has no reactions left', function () {
    $review = PrReview::factory()->create(['repo' => 'acme/api']);
    $comment = PrReviewComment::factory()->create(['pr_review_id' => $review->id, 'github_comment_id' => 556, 'thumbs_up' => 1]);
    PrReviewCommentReaction::create(['pr_review_comment_id' => $comment->id, 'github_reaction_id' => 99, 'github_user_login' => 'gone', 'github_user_id' => 100, 'content' => '+1', 'reacted_at' => now()]);
    $github = mock(GitHubAppService::class);
    $github->shouldReceive('listCommentReactions')->once()->andReturn([]);

    (new PollPullRequestReactionsJob)->handle($github);

    expect($comment->fresh()->thumbs_up)->toBe(0)->and(PrReviewCommentReaction::count())->toBe(0);
});
