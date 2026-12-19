<?php

use App\Channels\GitHub\AppService;
use App\Channels\GitHub\PollPullRequestReactionsJob;
use App\Jobs\Threads\PostFindingReactionJob;
use App\Models\ActionRun;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\PrReviewCommentReaction;
use App\Models\PrReviewFinding;
use App\Models\PrReviewRating;
use App\Models\User;
use App\Services\ReviewFindings\ReviewRatings;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

function findingWithComment(): PrReviewFinding
{
    $review = PrReview::factory()->create(['repo' => 'acme/api', 'pr_number' => 42, 'pr_url' => 'https://github.com/acme/api/pull/42']);
    $comment = PrReviewComment::factory()->create(['pr_review_id' => $review->id, 'github_comment_id' => 555]);

    return PrReviewFinding::factory()->create(['pr_review_id' => $review->id, 'placement' => 'inline', 'pr_review_comment_id' => $comment->id]);
}

function linkedUser(string $login = 'amorgan'): User
{
    return User::factory()->withGitHub(4242, $login)->create(['github_access_token' => 'ghu_token']);
}

test('a rating is saved in Yak and queued for GitHub without calling out on the request', function () {
    Queue::fake();
    Http::preventStrayRequests();
    $finding = findingWithComment();
    $user = linkedUser();

    $this->actingAs($user)->post(route('review-findings.rating', $finding), ['value' => 'up'])->assertRedirect();

    $rating = PrReviewRating::sole();
    expect($rating->value)->toBe('up')->and($rating->user_id)->toBe($user->id)->and($rating->github_login)->toBe('amorgan')->and($rating->github_status)->toBe('pending');
    Queue::assertPushed(PostFindingReactionJob::class);
});

test('a finding without a GitHub comment, or a person without GitHub, is saved in Yak only', function () {
    Queue::fake();
    $placed = PrReviewFinding::factory()->placement('nitpick')->create();
    $finding = findingWithComment();

    $this->actingAs(linkedUser())->post(route('review-findings.rating', $placed), ['value' => 'up'])->assertRedirect();
    $this->actingAs(User::factory()->create())->post(route('review-findings.rating', $finding), ['value' => 'down', 'reason' => 'noise', 'note' => 'too picky'])->assertRedirect();

    expect(PrReviewRating::pluck('github_status')->all())->toBe(['yak_only', 'yak_only']);
    expect(PrReviewRating::where('value', 'down')->sole())->reason->toBe('noise')->note->toBe('too picky');
    Queue::assertNothingPushed();
});

test('the latest rating of a person on a finding replaces the earlier one', function () {
    Queue::fake();
    $finding = findingWithComment();
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('review-findings.rating', $finding), ['value' => 'down', 'reason' => 'wrong']);
    $this->actingAs($user)->post(route('review-findings.rating', $finding), ['value' => 'up', 'reason' => 'wrong', 'note' => 'ignored']);

    expect(PrReviewRating::count())->toBe(1);
    $only = PrReviewRating::sole();
    expect([$only->value, $only->reason, $only->note])->toBe(['up', null, null]);
});

test('a rating needs a known value and reason', function () {
    $finding = findingWithComment();

    $this->actingAs(User::factory()->create())->post(route('review-findings.rating', $finding), ['value' => 'meh'])->assertSessionHasErrors('value');
    $this->actingAs(User::factory()->create())->post(route('review-findings.rating', $finding), ['value' => 'down', 'reason' => 'because'])->assertSessionHasErrors('reason');
});

test('the job posts the reaction as the person and keeps its id', function () {
    Http::fake(['api.github.com/repos/acme/api/pulls/comments/555/reactions' => Http::response(['id' => 9001, 'content' => '+1'], 201)]);
    $finding = findingWithComment();
    $user = linkedUser();
    $rating = app(ReviewRatings::class)->record($user, $finding, 'up', null, null);
    $run = ActionRun::factory()->create(['subject_type' => $rating->getMorphClass(), 'subject_id' => $rating->id, 'kind' => PostFindingReactionJob::kindFor($rating->id)]);

    (new PostFindingReactionJob($run->id, $rating->id))->handle();

    Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer ghu_token') && $request['content'] === '+1');
    expect($rating->refresh())->github_reaction_id->toBe(9001)->github_status->toBe('posted');
    expect($run->refresh()->status)->toBe('done');
});

test('a reaction GitHub refuses leaves the Yak rating and marks it failed', function () {
    Http::fake(['api.github.com/*' => Http::response(['message' => 'Forbidden'], 403)]);
    $finding = findingWithComment();
    $rating = app(ReviewRatings::class)->record(linkedUser(), $finding, 'down', 'wrong', null);
    $run = ActionRun::factory()->create(['subject_type' => $rating->getMorphClass(), 'subject_id' => $rating->id, 'kind' => PostFindingReactionJob::kindFor($rating->id)]);

    (new PostFindingReactionJob($run->id, $rating->id))->handle();

    $rating->refresh();
    expect([$rating->value, $rating->reason, $rating->github_status, $rating->github_reaction_id])->toBe(['down', 'wrong', 'failed', null]);
});

test('changing the thumb takes the old reaction back first', function () {
    Http::fake([
        'api.github.com/repos/acme/api/pulls/comments/555/reactions/9001' => Http::response(null, 204),
        'api.github.com/repos/acme/api/pulls/comments/555/reactions' => Http::response(['id' => 9002], 201),
    ]);
    $finding = findingWithComment();
    $user = linkedUser();
    $rating = app(ReviewRatings::class)->record($user, $finding, 'up', null, null);
    $rating->update(['github_reaction_id' => 9001, 'github_reaction_content' => '+1', 'github_status' => 'posted']);
    $rating = app(ReviewRatings::class)->record($user, $finding, 'down', null, null);
    $run = ActionRun::factory()->create(['subject_type' => $rating->getMorphClass(), 'subject_id' => $rating->id, 'kind' => PostFindingReactionJob::kindFor($rating->id)]);

    (new PostFindingReactionJob($run->id, $rating->id))->handle();

    Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/reactions/9001'));
    expect($rating->refresh())->github_reaction_id->toBe(9002)->github_reaction_content->toBe('-1');
});

test('a thumb flipped while the reaction is posted ends with the new thumb on GitHub', function () {
    $finding = findingWithComment();
    $user = linkedUser();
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
    $run = ActionRun::factory()->create(['subject_type' => $rating->getMorphClass(), 'subject_id' => $rating->id, 'kind' => PostFindingReactionJob::kindFor($rating->id)]);

    (new PostFindingReactionJob($run->id, $rating->id))->handle();

    Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/reactions/9001'));
    $rating->refresh();
    expect($rating->getAttribute('value'))->toBe('down');
    expect($rating)->github_reaction_id->toBe(9002)->github_reaction_content->toBe('-1')->github_status->toBe('posted');
});

test('a person who rated in Yak and reacted on GitHub counts once', function () {
    $finding = findingWithComment();
    $user = linkedUser('amorgan');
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
    $finding = findingWithComment();
    app(ReviewRatings::class)->record(linkedUser('amorgan'), $finding, 'up', null, null)->update(['github_reaction_id' => 9001]);
    $this->mock(AppService::class)->shouldReceive('listCommentReactions')->andReturn([
        ['id' => 9001, 'content' => '+1', 'user' => ['login' => 'amorgan', 'id' => 4242], 'created_at' => now()->toIso8601String()],
    ]);

    (new PollPullRequestReactionsJob)->handle(app(AppService::class));

    expect($finding->comment->refresh())->thumbs_up->toBe(1);
});

test('the review page lists a thumbs down reason beside the counts', function () {
    $finding = findingWithComment();
    app(ReviewRatings::class)->record(User::factory()->create(), $finding, 'down', 'noise', null);
    app(ReviewRatings::class)->record(User::factory()->create(), $finding, 'down', 'noise', null);
    app(ReviewRatings::class)->record(User::factory()->create(), $finding, 'down', 'wrong', null);

    $this->actingAs(User::factory()->create())->get(route('pr-reviews'))->assertInertia(fn ($page) => $page
        ->where('comments.data.0.thumbsDown', 3)
        ->where('comments.data.0.downReasons', [['label' => 'Noise / nitpick', 'count' => 2], ['label' => 'Wrong', 'count' => 1]]));
});

test('a rating of a finding without a comment is counted in the stats', function () {
    $finding = PrReviewFinding::factory()->placement('nitpick')->create(['category' => 'Simplicity']);
    app(ReviewRatings::class)->record(User::factory()->create(), $finding, 'down', null, null);

    $this->actingAs(User::factory()->create())->get(route('pr-reviews'))->assertInertia(fn ($page) => $page
        ->where('stats.thumbsUpRate', 0)
        ->where('stats.mostDownvotedCategory', 'Simplicity'));
});
