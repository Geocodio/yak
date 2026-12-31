<?php

use App\Channels\GitHub\AppService;
use App\Channels\GitHub\PollPullRequestReactionsJob;
use App\Enums\RepositoryPermission;
use App\Jobs\Threads\PostFindingReactionJob;
use App\Models\ActionRun;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\PrReviewCommentReaction;
use App\Models\PrReviewFinding;
use App\Models\PrReviewRating;
use App\Models\Repository;
use App\Models\User;
use App\Services\ReviewFindings\ReviewRatings;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

function reviewsG3Finding(): PrReviewFinding
{
    $review = PrReview::factory()->create(['repo' => 'acme/api', 'pr_number' => 42, 'pr_url' => 'https://github.com/acme/api/pull/42']);
    $comment = PrReviewComment::factory()->create(['pr_review_id' => $review->id, 'github_comment_id' => 555]);

    return PrReviewFinding::factory()->create(['pr_review_id' => $review->id, 'placement' => 'inline', 'pr_review_comment_id' => $comment->id]);
}

/** The action run of the job that posts the reaction of a rating. */
function reviewsG3Post(PrReviewRating $rating): ActionRun
{
    $run = ActionRun::factory()->create(['subject_type' => $rating->getMorphClass(), 'subject_id' => $rating->id, 'kind' => PostFindingReactionJob::kindFor($rating->id)]);
    (new PostFindingReactionJob($run->id, $rating->id))->handle();

    return $run->refresh();
}

function reviewsG3Linked(string $login = 'amorgan'): User
{
    return User::factory()->withGitHub(4242, $login)->create(['github_access_token' => 'ghu_token']);
}

test('a rating is saved in Yak and queued for GitHub without calling out on the request', function () {
    Queue::fake();
    Http::preventStrayRequests();
    $finding = reviewsG3Finding();
    $user = reviewsG3Linked();

    $this->actingAs($user)->post(route('review-findings.rating', $finding), ['value' => 'up'])->assertRedirect();

    $rating = PrReviewRating::sole();
    expect($rating->value)->toBe('up')->and($rating->user_id)->toBe($user->id)->and($rating->github_login)->toBe('amorgan')->and($rating->github_status)->toBe('pending');
    Queue::assertPushed(PostFindingReactionJob::class);
});

test('a finding without a GitHub comment, or a person without GitHub, is saved in Yak only', function () {
    Queue::fake();
    $placed = PrReviewFinding::factory()->placement('nitpick')->create();
    $finding = reviewsG3Finding();

    $this->actingAs(reviewsG3Linked())->post(route('review-findings.rating', $placed), ['value' => 'up'])->assertRedirect();
    $this->actingAs(User::factory()->create())->post(route('review-findings.rating', $finding), ['value' => 'down', 'reason' => 'noise', 'note' => 'too picky'])->assertRedirect();

    expect(PrReviewRating::pluck('github_status')->all())->toBe(['yak_only', 'yak_only']);
    expect(PrReviewRating::where('value', 'down')->sole())->reason->toBe('noise')->note->toBe('too picky');
    Queue::assertNothingPushed();
});

test('the latest rating of a person on a finding replaces the earlier one', function () {
    Queue::fake();
    $finding = reviewsG3Finding();
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('review-findings.rating', $finding), ['value' => 'down', 'reason' => 'wrong']);
    $this->actingAs($user)->post(route('review-findings.rating', $finding), ['value' => 'up', 'reason' => 'wrong', 'note' => 'ignored']);

    expect(PrReviewRating::count())->toBe(1);
    $only = PrReviewRating::sole();
    expect([$only->value, $only->reason, $only->note])->toBe(['up', null, null]);
});

test('a rating needs a signed-in person, a known value and a known reason', function () {
    $finding = reviewsG3Finding();

    $this->post(route('review-findings.rating', $finding), ['value' => 'up'])->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create())->post(route('review-findings.rating', $finding), ['value' => 'meh'])->assertSessionHasErrors('value');
    $this->actingAs(User::factory()->create())->post(route('review-findings.rating', $finding), ['value' => 'down', 'reason' => 'because'])->assertSessionHasErrors('reason');
});

test('the job posts the reaction as the person and keeps its id', function () {
    Http::fake(['api.github.com/repos/acme/api/pulls/comments/555/reactions' => Http::response(['id' => 9001, 'content' => '+1'], 201)]);
    $finding = reviewsG3Finding();
    $user = reviewsG3Linked();
    $rating = app(ReviewRatings::class)->record($user, $finding, 'up', null, null);
    $run = reviewsG3Post($rating);

    Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer ghu_token') && $request['content'] === '+1');
    expect($rating->refresh())->github_reaction_id->toBe(9001)->github_status->toBe('posted');
    expect($run->status)->toBe('done');
});

test('a reaction GitHub refuses leaves the Yak rating and marks it failed', function () {
    Http::fake(['api.github.com/*' => Http::response(['message' => 'Forbidden'], 403)]);
    $finding = reviewsG3Finding();
    $rating = app(ReviewRatings::class)->record(reviewsG3Linked(), $finding, 'down', 'wrong', null);
    reviewsG3Post($rating);

    $rating->refresh();
    expect([$rating->value, $rating->reason, $rating->github_status, $rating->github_reaction_id])->toBe(['down', 'wrong', 'failed', null]);
});

test('changing the thumb takes the old reaction back first', function () {
    Http::fake([
        'api.github.com/repos/acme/api/pulls/comments/555/reactions/9001' => Http::response(null, 204),
        'api.github.com/repos/acme/api/pulls/comments/555/reactions' => Http::response(['id' => 9002], 201),
    ]);
    $finding = reviewsG3Finding();
    $user = reviewsG3Linked();
    $rating = app(ReviewRatings::class)->record($user, $finding, 'up', null, null);
    $rating->update(['github_reaction_id' => 9001, 'github_reaction_content' => '+1', 'github_status' => 'posted']);
    $rating = app(ReviewRatings::class)->record($user, $finding, 'down', null, null);
    reviewsG3Post($rating);

    Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/reactions/9001'));
    expect($rating->refresh())->github_reaction_id->toBe(9002)->github_reaction_content->toBe('-1');
});

test('a thumb flipped while the reaction is posted ends with the new thumb on GitHub', function () {
    $finding = reviewsG3Finding();
    $user = reviewsG3Linked();
    $rating = app(ReviewRatings::class)->record($user, $finding, 'up', null, null);
    $posted = 0;
    Http::fake([
        'api.github.com/repos/acme/api/pulls/comments/555/reactions/9001' => Http::response(null, 204),
        'api.github.com/repos/acme/api/pulls/comments/555/reactions' => function () use ($rating, &$posted) {
            if (++$posted === 1) {
                PrReviewRating::query()->whereKey($rating->id)->update(['value' => 'down']);
            }

            return Http::response(['id' => 9000 + $posted], 201);
        },
    ]);
    $run = reviewsG3Post($rating);

    Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/reactions/9001'));
    $rating->refresh();
    expect($rating->getAttribute('value'))->toBe('down');
    expect($rating)->github_reaction_id->toBe(9002)->github_reaction_content->toBe('-1')->github_status->toBe('posted');
});

test('a person who rated in Yak and reacted on GitHub counts once', function () {
    $finding = reviewsG3Finding();
    $user = reviewsG3Linked('amorgan');
    $rating = app(ReviewRatings::class)->record($user, $finding, 'up', null, null);
    $rating->update(['github_reaction_id' => 9001]);
    // The reaction Yak posted, and the same person's other reaction, plus a stranger's.
    PrReviewCommentReaction::factory()->create(['pr_review_comment_id' => $finding->pr_review_comment_id, 'github_reaction_id' => 9001, 'github_user_login' => 'amorgan', 'content' => '+1']);
    PrReviewCommentReaction::factory()->create(['pr_review_comment_id' => $finding->pr_review_comment_id, 'github_reaction_id' => 9003, 'github_user_login' => 'AMorgan', 'content' => '+1', 'reacted_at' => now()->subDay()]);
    PrReviewCommentReaction::factory()->create(['pr_review_comment_id' => $finding->pr_review_comment_id, 'github_reaction_id' => 9004, 'github_user_login' => 'octocat', 'content' => '-1']);

    expect(app(ReviewRatings::class)->tally([$finding->id]))->toBe([$finding->id => ['up' => 1, 'down' => 1]]);

    app(ReviewRatings::class)->refreshComment($finding->comment);
    expect($finding->comment->refresh())->thumbs_up->toBe(1)->thumbs_down->toBe(1);
});

test('the reaction poll keeps counting a rated finding once', function () {
    $finding = reviewsG3Finding();
    app(ReviewRatings::class)->record(reviewsG3Linked('amorgan'), $finding, 'up', null, null)->update(['github_reaction_id' => 9001]);
    $this->mock(AppService::class)->shouldReceive('listCommentReactions')->andReturn([
        ['id' => 9001, 'content' => '+1', 'user' => ['login' => 'amorgan', 'id' => 4242], 'created_at' => now()->toIso8601String()],
    ]);

    (new PollPullRequestReactionsJob)->handle(app(AppService::class));

    expect($finding->comment->refresh())->thumbs_up->toBe(1);
});

test('the review page lists the thumbs down reasons and counts the ratings of a finding without a comment', function () {
    $finding = reviewsG3Finding();
    foreach (['noise', 'noise', 'wrong'] as $reason) {
        app(ReviewRatings::class)->record(User::factory()->create(), $finding, 'down', $reason, null);
    }
    app(ReviewRatings::class)->record(User::factory()->create(), PrReviewFinding::factory()->placement('nitpick')->create(['category' => 'Simplicity']), 'down', null, null);
    $finding->comment->update(['category' => 'Performance']);
    foreach (range(1, 2) as $n) {
        app(ReviewRatings::class)->record(User::factory()->create(), PrReviewFinding::factory()->placement('nitpick')->create(['category' => 'Simplicity']), 'down', null, null);
    }
    app(ReviewRatings::class)->record(User::factory()->create(), PrReviewFinding::factory()->placement('nitpick')->create(), 'up', null, null);

    $this->actingAs(User::factory()->create())->get(route('pr-reviews'))->assertInertia(fn ($page) => $page
        ->where('comments.data.0.thumbsDown', 3)
        ->where('comments.data.0.downReasons', [['label' => 'Noise / nitpick', 'count' => 2], ['label' => 'Wrong', 'count' => 1]])
        // One thumbs up of the five things rated: the comment, and four findings without one.
        ->where('stats.thumbsUpRate', 20)
        ->where('stats.mostDownvotedCategory', 'Performance'));
});

test('a person who cannot open the repository cannot rate its findings', function () {
    Queue::fake();
    $repository = Repository::factory()->create(['slug' => 'acme/api']);
    $finding = reviewsG3Finding();
    $stranger = reviewsG3Linked();
    askGitHubWhoOpensRepositories();

    $this->actingAs($stranger)->post(route('review-findings.rating', $finding), ['value' => 'up'])->assertNotFound();

    expect(PrReviewRating::count())->toBe(0);
    Queue::assertNothingPushed();

    letOpen($repository, RepositoryPermission::Read, $stranger);
    app()->forgetScopedInstances();
    $this->post(route('review-findings.rating', $finding), ['value' => 'up'])->assertRedirect();
    expect(PrReviewRating::count())->toBe(1);
});
