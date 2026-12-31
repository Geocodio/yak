<?php

use App\Enums\RepositoryPermission;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\PrReviewCommentReaction;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->actingAs($this->viewer = User::factory()->create());
});

/** A comment with a fixed, plain shape; `$review` sets the review it is on. */
function reviewsG3Comment(array $comment = [], array $review = []): PrReviewComment
{
    return PrReviewComment::factory()->create([
        'pr_review_id' => PrReview::factory()->create($review + ['repo' => 'acme/api', 'review_scope' => 'full', 'submitted_at' => now()->subDays(2)])->id,
        'severity' => 'consider', 'category' => 'Performance', 'file_path' => 'b.php', 'thumbs_up' => 0, 'thumbs_down' => 0, 'is_suggestion' => false,
        ...$comment,
    ]);
}

/** @return list<string> the files of the comments the page lists, in its order */
function reviewsG3Listed(array $query): array
{
    return array_column(test()->get(route('pr-reviews', $query))->assertOk()->viewData('page')['props']['comments']['data'], 'filePath');
}

test('the feedback table filters and sorts the comments', function () {
    reviewsG3Comment(['file_path' => 'b.php']);
    $odd = reviewsG3Comment(['file_path' => 'a.php', 'severity' => 'must_fix', 'category' => 'Simplicity'], ['repo' => 'acme/dashboard', 'review_scope' => 'incremental', 'submitted_at' => now()->subDays(3)]);
    PrReviewCommentReaction::factory()->create(['pr_review_comment_id' => $odd->id, 'github_user_login' => 'octocat']);
    reviewsG3Comment(['file_path' => 'c.php', 'thumbs_down' => 1], ['submitted_at' => now()->subDay()]);

    expect(reviewsG3Listed(['severity' => 'must_fix']))->toBe(['a.php'])
        ->and(reviewsG3Listed(['category' => 'Simplicity']))->toBe(['a.php'])
        ->and(reviewsG3Listed(['repo' => 'acme/dashboard']))->toBe(['a.php'])
        ->and(reviewsG3Listed(['scope' => 'incremental']))->toBe(['a.php'])
        ->and(reviewsG3Listed(['reviewer' => 'octocat']))->toBe(['a.php'])
        ->and(reviewsG3Listed(['reactions' => '1']))->toBe(['c.php'])
        // Newest review first, also for a column that is not sortable.
        ->and(reviewsG3Listed([]))->toBe(['c.php', 'b.php', 'a.php'])
        ->and(reviewsG3Listed(['sort' => 'file_path', 'dir' => 'asc']))->toBe(['a.php', 'b.php', 'c.php']);

    $this->get(route('pr-reviews', ['sort' => 'file_path', 'dir' => 'asc', 'severity' => 'must_fix']))->assertInertia(fn (Assert $page) => $page
        ->component('PrReviews/Index')
        ->where('filters.severity', ['must_fix'])
        ->where('filters.sort', 'file_path')
        ->where('filters.dir', 'asc'));
    $this->get(route('pr-reviews', ['sort' => 'not_a_real_column']))->assertInertia(fn (Assert $page) => $page->where('filters.sort', 'submitted_at'));
});

test('the page reports the totals and what each person reacted', function () {
    $liked = reviewsG3Comment(['is_suggestion' => true, 'thumbs_up' => 2]);
    reviewsG3Comment(['category' => 'Simplicity', 'thumbs_down' => 3], ['repo' => 'acme/api']);
    PrReviewCommentReaction::factory()->create(['pr_review_comment_id' => $liked->id, 'github_user_login' => 'octocat', 'content' => '+1']);
    PrReviewCommentReaction::factory()->create(['pr_review_comment_id' => $liked->id, 'github_user_login' => 'octocat', 'content' => '-1']);

    $this->get(route('pr-reviews'))->assertInertia(fn (Assert $page) => $page
        ->has('comments.data', 2)
        ->has('filters')
        ->where('stats.reviews', 2)
        ->where('stats.suggestions', 1)
        ->where('stats.thumbsUpRate', 50)
        ->where('stats.mostDownvotedCategory', 'Simplicity')
        ->has('reviewerStats', 1, fn (Assert $row) => $row->where('login', 'octocat')->where('total', 2)->where('up', 1)->where('down', 1)->etc()));
});

test('the page is empty before the first review', function () {
    $this->get(route('pr-reviews'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('stats.reviews', 0)
        ->where('stats.thumbsUpRate', 0)
        ->where('stats.mostDownvotedCategory', null)
        ->has('comments.data', 0)
        ->has('inProgress', 0));
});

test('comments is served as a scroll and merge prop, 50 to a page', function () {
    $review = PrReview::factory()->create();
    PrReviewComment::factory()->count(51)->create(['pr_review_id' => $review->id]);
    $version = $this->get(route('pr-reviews'), ['X-Inertia' => 'true'])->headers->get('X-Inertia-Version');

    $response = $this->get(route('pr-reviews', ['page' => 2]), [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => $version,
        'X-Inertia-Partial-Data' => 'comments',
        'X-Inertia-Partial-Component' => 'PrReviews/Index',
    ])->assertOk()->json();

    expect($response['mergeProps'])->toContain('comments.data')
        ->and($response['matchPropsOn'])->toContain('comments.data.id')
        ->and($response['scrollProps']['comments'])->toMatchArray(['pageName' => 'page', 'previousPage' => 1, 'nextPage' => null, 'currentPage' => 2])
        ->and($response['props']['comments']['data'])->toHaveCount(1);
});

function reviewsG3ReviewTask(int $number, array $attributes = [], array $context = []): YakTask
{
    return seedReviewRun(['context' => json_encode(['pr_number' => $number, 'title' => "Title {$number}", ...$context]), ...$attributes], $number, $attributes['repo'] ?? 'acme/api');
}

test('running reviews are listed before queued ones, and finished ones are left out', function () {
    $queued = reviewsG3ReviewTask(11, ['created_at' => now()->subMinutes(10)]);
    $running = reviewsG3ReviewTask(12, ['status' => TaskStatus::Running, 'created_at' => now()->subMinutes(5), 'started_at' => now()->subMinutes(2)]);
    reviewsG3ReviewTask(13, ['status' => TaskStatus::Success]);
    reviewsG3ReviewTask(14, ['status' => TaskStatus::Failed]);
    reviewsG3ReviewTask(15, ['repo' => 'acme/planner', 'created_at' => now(), 'description' => 'Review PR #15'], ['title' => '']);
    YakTask::factory()->create(['mode' => TaskMode::Fix, 'status' => TaskStatus::Running]);

    $this->get(route('pr-reviews'))->assertInertia(fn (Assert $page) => $page
        ->has('inProgress', 3)
        ->where('inProgress.0.id', $running->public_id)
        ->where('inProgress.0.status', 'running')
        ->where('inProgress.0.prNumber', 12)
        ->where('inProgress.0.title', 'Title 12')
        ->where('inProgress.0.repoSlug', 'acme/api')
        ->where('inProgress.0.url', route('pr-reviews.for-pr', ['acme/api', 12]))
        ->where('inProgress.0.startedAt', now()->subMinutes(2)->toIso8601String())
        ->where('inProgress.1.id', $queued->public_id)
        ->where('inProgress.1.status', 'queued')
        ->where('inProgress.1.startedAt', null)
        ->where('inProgress.2.title', 'Review PR #15'));

    $this->get(route('pr-reviews', ['repo' => 'acme/planner']))->assertInertia(fn (Assert $page) => $page
        ->has('inProgress', 1)
        ->where('inProgress.0.prNumber', 15));
});

test('the comments on a review of another person\'s private thread stay out, with and without filters', function () {
    $hidden = YakTask::factory()->create(['thread_id' => Thread::factory()->private(User::factory()->create())->create()->id]);
    reviewsG3Comment([], ['yak_task_id' => $hidden->id, 'repo' => 'acme/secret']);

    expect(reviewsG3Listed([]))->toBe([])
        ->and(reviewsG3Listed(['repo' => 'acme/secret']))->toBe([])
        ->and(reviewsG3Listed(['scope' => 'full']))->toBe([]);
});

test('a person sees nothing of a repository they cannot open', function () {
    $open = Repository::factory()->create(['slug' => 'acme/api']);
    Repository::factory()->create(['slug' => 'acme/secret']);
    $shown = reviewsG3Comment(['file_path' => 'open.php'], ['yak_task_id' => YakTask::factory()->create(['repo' => 'acme/api'])->id]);
    $secret = reviewsG3Comment(['file_path' => 'secret.php', 'category' => 'Secrets', 'is_suggestion' => true], ['repo' => 'acme/secret', 'yak_task_id' => YakTask::factory()->create(['repo' => 'acme/secret'])->id]);
    reviewsG3ReviewTask(21, ['repo' => 'acme/secret']);
    PrReviewCommentReaction::factory()->create(['pr_review_comment_id' => $shown->id, 'github_user_login' => 'octocat']);
    PrReviewCommentReaction::factory()->create(['pr_review_comment_id' => $secret->id, 'github_user_login' => 'insider']);
    askGitHubWhoOpensRepositories();
    letOpen($open, RepositoryPermission::Read, $this->viewer);

    expect(reviewsG3Listed([]))->toBe(['open.php'])
        ->and(reviewsG3Listed(['repo' => 'acme/secret']))->toBe([]);

    $this->get(route('pr-reviews'))->assertInertia(fn (Assert $page) => $page
        ->has('inProgress', 0)
        ->where('stats.reviews', 1)
        ->where('stats.suggestions', 0)
        ->has('reviewerStats', 1, fn (Assert $row) => $row->where('login', 'octocat')->etc())
        ->where('filters.options.reviewers', ['octocat'])
        ->where('filters.options', fn ($options) => ! in_array('acme/secret', collect($options['repos'])->all(), true) && ! in_array('Secrets', collect($options['categories'])->all(), true)));
});
