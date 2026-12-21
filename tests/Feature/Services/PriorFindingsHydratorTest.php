<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\PrReviewFinding;
use App\Models\YakTask;
use App\Services\PriorFindingsHydrator;
use App\Services\ReviewFindings\ReferencedLines;

beforeEach(function () {
    config()->set('yak.channels.github.installation_id', 12345);
});

it('returns hydrated prior findings filtered by unresolved threads', function () {
    $task = YakTask::factory()->create([
        'pr_url' => 'https://github.com/acme/api/pull/77',
    ]);

    $review = PrReview::factory()->create([
        'pr_url' => 'https://github.com/acme/api/pull/77',
        'commit_sha_reviewed' => 'old',
    ]);
    $resolvedComment = PrReviewComment::factory()->create([
        'pr_review_id' => $review->id,
        'github_comment_id' => 1001,
        'file_path' => 'app/A.php',
        'line_number' => 5,
        'severity' => 'must_fix',
        'category' => 'Performance',
        'body' => 'Resolved by author.',
    ]);
    $unresolvedComment = PrReviewComment::factory()->create([
        'pr_review_id' => $review->id,
        'github_comment_id' => 2002,
        'file_path' => 'app/B.php',
        'line_number' => 10,
        'severity' => 'should_fix',
        'category' => 'Simplicity',
        'body' => 'Still open.',
    ]);

    $github = mock(GitHubAppService::class);
    $github->shouldReceive('listReviewThreads')->with(12345, 'acme/api', 77)->andReturn([
        ['thread_id' => 't1', 'is_resolved' => true, 'comment_database_ids' => [1001]],
        ['thread_id' => 't2', 'is_resolved' => false, 'comment_database_ids' => [2002]],
    ]);
    app()->instance(GitHubAppService::class, $github);

    $changedFiles = ['app/B.php'];

    $hydrated = app(PriorFindingsHydrator::class)
        ->hydrate('acme/api', 77, 'https://github.com/acme/api/pull/77', $changedFiles);

    expect($hydrated)->toHaveCount(1)
        ->and($hydrated[0])->toBe([
            'comment_id' => 2002,
            'file' => 'app/B.php',
            'line' => 10,
            'severity' => 'should_fix',
            'category' => 'Simplicity',
            'body' => 'Still open.',
            'file_changed_in_this_push' => true,
        ]);
});

it('skips findings that already have a resolution_reply_github_id (idempotent on retry)', function () {
    $review = PrReview::factory()->create([
        'pr_url' => 'https://github.com/acme/api/pull/77',
    ]);
    PrReviewComment::factory()->create([
        'pr_review_id' => $review->id,
        'github_comment_id' => 3003,
        'resolution_reply_github_id' => 50,
    ]);

    $github = mock(GitHubAppService::class);
    $github->shouldReceive('listReviewThreads')->andReturn([
        ['thread_id' => 't', 'is_resolved' => false, 'comment_database_ids' => [3003]],
    ]);
    app()->instance(GitHubAppService::class, $github);

    $hydrated = app(PriorFindingsHydrator::class)
        ->hydrate('acme/api', 77, 'https://github.com/acme/api/pull/77', []);

    expect($hydrated)->toBe([]);
});

it('skips sticky decisions whose reply failed (does not retry on next push)', function () {
    $review = PrReview::factory()->create([
        'pr_url' => 'https://github.com/acme/api/pull/77',
    ]);

    // FIXED with no reply id (reply API failed): sticky, do not re-present.
    PrReviewComment::factory()->create([
        'pr_review_id' => $review->id,
        'github_comment_id' => 4001,
        'resolution_status' => 'fixed',
        'resolution_reply_github_id' => null,
    ]);
    // STILL_OUTSTANDING: a later push may solve it, so it is judged again.
    PrReviewComment::factory()->create([
        'pr_review_id' => $review->id,
        'github_comment_id' => 4002,
        'resolution_status' => 'still_outstanding',
        'resolution_reply_github_id' => null,
    ]);
    // UNTOUCHED on a previous push: re-present (file may now be touched).
    PrReviewComment::factory()->create([
        'pr_review_id' => $review->id,
        'github_comment_id' => 4003,
        'resolution_status' => 'untouched',
        'resolution_reply_github_id' => null,
        'file_path' => 'app/Foo.php',
        'line_number' => 1,
        'severity' => 'should_fix',
        'category' => 'Simplicity',
        'body' => 'still around',
    ]);

    $github = mock(GitHubAppService::class);
    $github->shouldReceive('listReviewThreads')->andReturn([
        ['thread_id' => 't1', 'is_resolved' => false, 'comment_database_ids' => [4001]],
        ['thread_id' => 't2', 'is_resolved' => false, 'comment_database_ids' => [4002]],
        ['thread_id' => 't3', 'is_resolved' => false, 'comment_database_ids' => [4003]],
    ]);
    app()->instance(GitHubAppService::class, $github);

    $hydrated = app(PriorFindingsHydrator::class)
        ->hydrate('acme/api', 77, 'https://github.com/acme/api/pull/77', ['app/Foo.php']);

    $ids = array_column($hydrated, 'comment_id');
    expect($ids)->toBe([4002, 4003]);
});

it('returns empty array and logs warning when GraphQL fails', function () {
    PrReviewComment::factory()->create(['github_comment_id' => 1001]);

    $github = mock(GitHubAppService::class);
    $github->shouldReceive('listReviewThreads')->andThrow(new RuntimeException('graphql exploded'));
    app()->instance(GitHubAppService::class, $github);

    $hydrated = app(PriorFindingsHydrator::class)
        ->hydrate('acme/api', 77, 'https://github.com/acme/api/pull/77', []);

    expect($hydrated)->toBe([]);
});

it('caps at max_prior_findings and drops oldest first', function () {
    config()->set('yak.pr_review.max_prior_findings', 2);

    $review = PrReview::factory()->create([
        'pr_url' => 'https://github.com/acme/api/pull/77',
    ]);

    foreach ([1001, 1002, 1003] as $i => $id) {
        PrReviewComment::factory()->create([
            'pr_review_id' => $review->id,
            'github_comment_id' => $id,
            'created_at' => now()->subMinutes(10 - $i),
        ]);
    }

    $github = mock(GitHubAppService::class);
    $github->shouldReceive('listReviewThreads')->andReturn([
        ['thread_id' => 't1', 'is_resolved' => false, 'comment_database_ids' => [1001]],
        ['thread_id' => 't2', 'is_resolved' => false, 'comment_database_ids' => [1002]],
        ['thread_id' => 't3', 'is_resolved' => false, 'comment_database_ids' => [1003]],
    ]);
    app()->instance(GitHubAppService::class, $github);

    $hydrated = app(PriorFindingsHydrator::class)
        ->hydrate('acme/api', 77, 'https://github.com/acme/api/pull/77', []);

    $ids = array_column($hydrated, 'comment_id');
    expect($ids)->toBe([1002, 1003]);
});

it('keeps findings with resolved threads when approval rounds need every stored finding', function () {
    $review = PrReview::factory()->create(['pr_url' => 'https://github.com/acme/api/pull/77']);
    PrReviewComment::factory()->create(['pr_review_id' => $review->id, 'github_comment_id' => 5001, 'resolution_status' => null]);

    $github = mock(GitHubAppService::class);
    $github->shouldReceive('listReviewThreads')->andReturn([
        ['thread_id' => 't1', 'is_resolved' => true, 'comment_database_ids' => [5001]],
    ]);
    app()->instance(GitHubAppService::class, $github);

    $hydrator = app(PriorFindingsHydrator::class);
    $url = 'https://github.com/acme/api/pull/77';

    expect($hydrator->hydrate('acme/api', 77, $url, []))->toBe([])
        ->and(array_column($hydrator->hydrate('acme/api', 77, $url, [], includeResolved: true), 'comment_id'))->toBe([5001]);
});

/**
 * @return array{PrReviewComment, PrReviewComment}
 */
function answeredFindings(): array
{
    $review = PrReview::factory()->create(['pr_url' => 'https://github.com/acme/api/pull/77']);
    $fixed = PrReviewComment::factory()->create([
        'pr_review_id' => $review->id, 'github_comment_id' => 5001, 'file_path' => 'app/A.php',
        'resolution_status' => 'fixed', 'resolution_reply_github_id' => 50,
    ]);
    $wontFix = PrReviewComment::factory()->create([
        'pr_review_id' => $review->id, 'github_comment_id' => 5002, 'file_path' => 'app/B.php', 'line_number' => 2,
        'resolution_status' => 'wont_fix', 'resolution_reply_github_id' => 51,
    ]);
    PrReviewFinding::factory()->create([
        'pr_review_id' => $review->id, 'pr_review_comment_id' => $wontFix->id, 'file_path' => 'app/B.php',
        'line_number' => 2, 'resolution_status' => 'wont_fix', 'lines_hash' => ReferencedLines::hash("one\ntwo\nthree", 2, 2),
    ]);

    $github = mock(GitHubAppService::class);
    $github->shouldReceive('listReviewThreads')->andReturn([]);
    app()->instance(GitHubAppService::class, $github);

    return [$fixed, $wontFix];
}

it('shows a fixed finding an address turn answered until a review confirms it, and a won\'t-fix one only when its lines changed', function (string $fileAtHead, array $expectedIds) {
    answeredFindings();

    $hydrated = app(PriorFindingsHydrator::class)
        ->hydrate('acme/api', 77, 'https://github.com/acme/api/pull/77', ['app/A.php'], readFileAtHead: fn (): string => $fileAtHead);

    expect(array_column($hydrated, 'comment_id'))->toBe($expectedIds)
        ->and(array_unique(array_column($hydrated, 'already_answered')))->toBe([true]);
})->with([
    'won\'t-fix lines unchanged' => ["one\ntwo\nthree", [5001]],
    'won\'t-fix lines changed' => ["one\nCHANGED\nthree", [5001, 5002]],
]);

it('does not show a fixed finding again once a review has confirmed it', function () {
    [$fixed] = answeredFindings();
    $fixed->update(['resolved_in_review_id' => PrReview::factory()->create()->id]);

    $hydrated = app(PriorFindingsHydrator::class)
        ->hydrate('acme/api', 77, 'https://github.com/acme/api/pull/77', [], readFileAtHead: fn (): string => "one\ntwo\nthree");

    expect($hydrated)->toBe([]);
});

it('keeps raising a won\'t-fix answer whose lines were never recorded', function () {
    [, $wontFix] = answeredFindings();
    $finding = PrReviewFinding::query()->where('pr_review_comment_id', $wontFix->id)->sole();
    $finding->update(['lines_hash' => null]);

    $hydrated = app(PriorFindingsHydrator::class)
        ->hydrate('acme/api', 77, 'https://github.com/acme/api/pull/77', [], readFileAtHead: fn (): string => "one\ntwo\nthree");

    expect(array_column($hydrated, 'comment_id'))->toBe([5001, 5002])
        ->and($finding->refresh()->lines_hash)->toBeNull();
});

it('returns the open findings without a comment since the last whole review, under their own negative id', function (): void {
    $url = 'https://github.com/acme/api/pull/77';
    $github = mock(GitHubAppService::class);
    $github->shouldReceive('listReviewThreads')->andReturn([]);
    app()->instance(GitHubAppService::class, $github);
    $finding = fn (PrReview $review, array $attributes = []): PrReviewFinding => PrReviewFinding::factory()->create(['pr_review_id' => $review->id, 'pr_review_comment_id' => null, 'pr_url' => $url, 'severity' => 'must_fix', 'resolution_status' => null, ...$attributes]);
    $finding(PrReview::factory()->create(['pr_url' => $url, 'review_scope' => 'full']));
    $whole = PrReview::factory()->create(['pr_url' => $url, 'review_scope' => 'full']);
    $open = $finding($whole);
    $finding($whole, ['resolution_status' => 'fixed']);
    $finding($whole, ['severity' => 'consider']);

    $hydrated = app(PriorFindingsHydrator::class)->hydrate('acme/api', 77, $url, []);

    expect(array_column($hydrated, 'comment_id'))->toBe([-$open->id])
        ->and($hydrated[0]['has_no_thread'])->toBeTrue();
});

it('returns a must-fix without a comment that will not be fixed only when its lines changed', function (): void {
    $url = 'https://github.com/acme/api/pull/77';
    $github = mock(GitHubAppService::class);
    $github->shouldReceive('listReviewThreads')->andReturn([]);
    app()->instance(GitHubAppService::class, $github);
    $review = PrReview::factory()->create(['pr_url' => $url, 'review_scope' => 'full']);
    $finding = PrReviewFinding::factory()->create(['pr_review_id' => $review->id, 'pr_review_comment_id' => null, 'pr_url' => $url, 'severity' => 'must_fix', 'line_number' => 2, 'resolution_status' => 'wont_fix', 'lines_hash' => ReferencedLines::hash("one\ntwo\nthree", 2, 2)]);
    $idsWith = fn (string $content): array => array_column(app(PriorFindingsHydrator::class)->hydrate('acme/api', 77, $url, [], readFileAtHead: fn (): string => $content), 'comment_id');

    expect($idsWith("one\ntwo\nthree"))->toBe([])
        ->and($idsWith("one\nrewritten\nthree"))->toBe([-$finding->id]);
});
