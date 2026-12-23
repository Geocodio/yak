<?php

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\PrReviewCommentReaction;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

test('index renders the feedback table with comments', function () {
    $review = PrReview::factory()->create(['repo' => 'acme/api', 'pr_number' => 50]);
    PrReviewComment::factory()->count(3)->create(['pr_review_id' => $review->id]);

    $this->get(route('pr-reviews'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('PrReviews/Index')
            ->has('comments.data', 3)
            ->has('stats')
            ->has('reviewerStats')
            ->has('filters'));
});

test('index filters by severity', function () {
    PrReviewComment::factory()->create(['severity' => 'must_fix']);
    PrReviewComment::factory()->create(['severity' => 'consider']);

    $this->get(route('pr-reviews', ['severity' => 'must_fix']))
        ->assertInertia(fn (Assert $page) => $page
            ->component('PrReviews/Index')
            ->has('comments.data', 1, fn (Assert $row) => $row
                ->where('severity', 'must_fix')
                ->etc())
            ->where('filters.severity', ['must_fix']));
});

test('index filters by category', function () {
    PrReviewComment::factory()->create(['category' => 'Simplicity']);
    PrReviewComment::factory()->create(['category' => 'Performance']);

    $this->get(route('pr-reviews', ['category' => 'Simplicity']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('comments.data', 1, fn (Assert $row) => $row
                ->where('category', 'Simplicity')
                ->etc()));
});

test('index filters by repo', function () {
    PrReview::factory()->create(['repo' => 'acme/api'])->comments()->save(PrReviewComment::factory()->make());
    PrReview::factory()->create(['repo' => 'acme/dashboard'])->comments()->save(PrReviewComment::factory()->make());

    $this->get(route('pr-reviews', ['repo' => 'acme/api']))
        ->assertInertia(fn (Assert $page) => $page->has('comments.data', 1));
});

test('the comments on a review of another person\'s private thread stay out, with and without filters', function () {
    $hidden = YakTask::factory()->create(['thread_id' => Thread::factory()->private(User::factory()->create())->create()->id]);
    $review = PrReview::factory()->create(['yak_task_id' => $hidden->id, 'repo' => 'acme/secret', 'review_scope' => 'full']);
    PrReviewComment::factory()->for($review, 'review')->create();

    $this->get(route('pr-reviews'))->assertInertia(fn (Assert $page) => $page->has('comments.data', 0));
    $this->get(route('pr-reviews', ['repo' => 'acme/secret']))->assertInertia(fn (Assert $page) => $page->has('comments.data', 0));
    $this->get(route('pr-reviews', ['scope' => 'full']))->assertInertia(fn (Assert $page) => $page->has('comments.data', 0));
});

test('index filters by scope', function () {
    $full = PrReview::factory()->create(['review_scope' => 'full']);
    $incremental = PrReview::factory()->incremental()->create();
    PrReviewComment::factory()->create(['pr_review_id' => $full->id]);
    PrReviewComment::factory()->create(['pr_review_id' => $incremental->id]);

    $this->get(route('pr-reviews', ['scope' => 'incremental']))
        ->assertInertia(fn (Assert $page) => $page->has('comments.data', 1));
});

test('index filters by reviewer reaction login', function () {
    $withReaction = PrReviewComment::factory()->create();
    PrReviewCommentReaction::factory()->create([
        'pr_review_comment_id' => $withReaction->id,
        'github_user_login' => 'octocat',
    ]);
    PrReviewComment::factory()->create();

    $this->get(route('pr-reviews', ['reviewer' => 'octocat']))
        ->assertInertia(fn (Assert $page) => $page->has('comments.data', 1));
});

test('index filters to reactions only', function () {
    $withReaction = PrReviewComment::factory()->create(['thumbs_up' => 1]);
    PrReviewComment::factory()->create(['thumbs_up' => 0, 'thumbs_down' => 0]);

    $this->get(route('pr-reviews', ['reactions' => '1']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('comments.data', 1, fn (Assert $row) => $row
                ->where('id', $withReaction->id)
                ->etc()));
});

test('index sorts comments', function () {
    PrReviewComment::factory()->create(['severity' => 'consider', 'file_path' => 'b.php']);
    PrReviewComment::factory()->create(['severity' => 'must_fix', 'file_path' => 'a.php']);

    $this->get(route('pr-reviews', ['sort' => 'file_path', 'dir' => 'asc']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('comments.data', 2, fn (Assert $row) => $row
                ->where('filePath', 'a.php')
                ->etc())
            ->where('filters.sort', 'file_path')
            ->where('filters.dir', 'asc'));
});

test('index ignores an unknown sort column', function () {
    PrReviewComment::factory()->create();

    $this->get(route('pr-reviews', ['sort' => 'not_a_real_column']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('filters.sort', 'submitted_at'));
});

test('index reports stats', function () {
    $review = PrReview::factory()->create();
    PrReviewComment::factory()->create(['pr_review_id' => $review->id, 'is_suggestion' => true, 'thumbs_up' => 2, 'thumbs_down' => 0]);
    PrReviewComment::factory()->create(['pr_review_id' => $review->id, 'is_suggestion' => false, 'thumbs_up' => 0, 'thumbs_down' => 3, 'category' => 'Simplicity']);

    $this->get(route('pr-reviews'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('stats.reviews', 1)
            ->where('stats.suggestions', 1)
            ->where('stats.mostDownvotedCategory', 'Simplicity'));
});

test('index reports reviewer stats grouped by reaction login', function () {
    $comment = PrReviewComment::factory()->create();
    PrReviewCommentReaction::factory()->create(['pr_review_comment_id' => $comment->id, 'github_user_login' => 'octocat', 'content' => '+1']);
    PrReviewCommentReaction::factory()->create(['pr_review_comment_id' => $comment->id, 'github_user_login' => 'octocat', 'content' => '-1']);

    $this->get(route('pr-reviews'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('reviewerStats', 1, fn (Assert $row) => $row
                ->where('login', 'octocat')
                ->where('total', 2)
                ->where('up', 1)
                ->where('down', 1)
                ->etc()));
});

test('index shows an empty state with no reviews', function () {
    $this->get(route('pr-reviews'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('stats.reviews', 0)
            ->has('comments.data', 0));
});

test('comments is served as a scroll/merge prop for infinite scroll', function () {
    PrReviewComment::factory()->count(51)->create();

    $version = $this->get(route('pr-reviews'), ['X-Inertia' => 'true'])->headers->get('X-Inertia-Version');

    $response = $this->get(route('pr-reviews', ['page' => 2]), [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => $version,
        'X-Inertia-Partial-Data' => 'comments',
        'X-Inertia-Partial-Component' => 'PrReviews/Index',
    ])->assertOk()->json();

    expect($response['mergeProps'] ?? [])->toContain('comments.data')
        ->and($response['matchPropsOn'] ?? [])->toContain('comments.data.id')
        ->and($response['scrollProps']['comments'])->toMatchArray([
            'pageName' => 'page',
            'previousPage' => 1,
            'nextPage' => null,
            'currentPage' => 2,
        ])
        ->and($response['props']['comments']['data'])->toHaveCount(1);
});

function reviewTask(array $attributes = [], array $context = []): YakTask
{
    $number = $attributes['pr_number'] ?? fake()->unique()->numberBetween(1, 9999);
    unset($attributes['pr_number']);

    return YakTask::factory()->create([
        'mode' => TaskMode::Review,
        'repo' => 'acme/api',
        'external_id' => "https://github.com/acme/api/pull/{$number}",
        'pr_url' => "https://github.com/acme/api/pull/{$number}",
        'context' => json_encode(['pr_number' => $number, 'title' => "Title {$number}", ...$context]),
        'status' => TaskStatus::Pending,
        ...$attributes,
    ]);
}

test('index lists running then queued reviews and leaves finished ones out', function () {
    $queued = reviewTask(['pr_number' => 11, 'created_at' => now()->subMinutes(10)]);
    $running = reviewTask(['pr_number' => 12, 'status' => TaskStatus::Running, 'created_at' => now()->subMinutes(5), 'started_at' => now()->subMinutes(2)]);
    reviewTask(['pr_number' => 13, 'status' => TaskStatus::Success]);
    reviewTask(['pr_number' => 14, 'status' => TaskStatus::Failed]);
    YakTask::factory()->create(['mode' => TaskMode::Fix, 'status' => TaskStatus::Running]);

    $this->get(route('pr-reviews'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('inProgress', 2)
            ->where('inProgress.0.id', $running->public_id)
            ->where('inProgress.0.status', 'running')
            ->where('inProgress.0.prNumber', 12)
            ->where('inProgress.0.title', 'Title 12')
            ->where('inProgress.0.repoSlug', 'acme/api')
            ->where('inProgress.0.url', route('pr-reviews.for-pr', ['acme/api', 12]))
            ->whereType('inProgress.0.startedAt', 'string')
            ->where('inProgress.1.id', $queued->public_id)
            ->where('inProgress.1.status', 'queued')
            ->where('inProgress.1.startedAt', null));
});

test('index limits the in-progress reviews to the repo filter', function () {
    reviewTask(['pr_number' => 21]);
    reviewTask(['pr_number' => 22, 'repo' => 'acme/planner']);

    $this->get(route('pr-reviews', ['repo' => 'acme/planner']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('inProgress', 1)
            ->where('inProgress.0.prNumber', 22));
});

test('index has no in-progress reviews when none are queued or running', function () {
    reviewTask(['status' => TaskStatus::Success]);

    $this->get(route('pr-reviews'))->assertInertia(fn (Assert $page) => $page->has('inProgress', 0));
});

test('an in-progress review falls back to the description when the context has no title', function () {
    reviewTask(['pr_number' => 31, 'description' => 'Review PR #31'], ['title' => '']);

    $this->get(route('pr-reviews'))->assertInertia(fn (Assert $page) => $page->where('inProgress.0.title', 'Review PR #31'));
});
