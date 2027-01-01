<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\PrReviewFinding;
use App\Services\PriorFindingsHydrator;
use App\Services\ReviewFindings\ReferencedLines;
use Illuminate\Support\Facades\Log;

const REVIEWS_G2_API_PR = 'https://github.com/acme/api/pull/77';

/** @param array<int, bool> $threads whether the thread of each comment id is resolved */
function reviewsG2Threads(array $threads = []): void
{
    $github = mock(GitHubAppService::class);
    $github->shouldReceive('listReviewThreads')->with(12345, 'acme/api', 77)->andReturn(array_map(
        fn (int $id, bool $isResolved): array => ['thread_id' => "t{$id}", 'is_resolved' => $isResolved, 'comment_database_ids' => [$id]],
        array_keys($threads), $threads,
    ));
    app()->instance(GitHubAppService::class, $github);
}

function reviewsG2Comment(PrReview $review, int $id, array $attributes = []): PrReviewComment
{
    return PrReviewComment::factory()->create(['pr_review_id' => $review->id, 'github_comment_id' => $id, ...$attributes]);
}

/** @return list<array<string, mixed>> */
function reviewsG2Hydrate(array $changedFiles = [], bool $includeResolved = false, ?string $fileAtHead = null): array
{
    return app(PriorFindingsHydrator::class)->hydrate('acme/api', 77, REVIEWS_G2_API_PR, $changedFiles, $includeResolved, $fileAtHead === null ? null : fn (): string => $fileAtHead);
}

beforeEach(function () {
    config()->set('yak.channels.github.installation_id', 12345);
    $this->review = PrReview::factory()->create(['pr_url' => REVIEWS_G2_API_PR, 'review_scope' => 'full']);
});

it('hands the open findings of unresolved threads to the next review', function () {
    reviewsG2Comment($this->review, 1001);
    reviewsG2Comment($this->review, 2002, ['file_path' => 'app/B.php', 'line_number' => 10, 'severity' => 'should_fix', 'category' => 'Simplicity', 'body' => 'Still open.']);
    // Another pull request's finding.
    reviewsG2Comment(PrReview::factory()->create(), 9009);
    reviewsG2Threads([1001 => true, 2002 => false]);

    expect(reviewsG2Hydrate(['app/B.php']))->toBe([[
        'comment_id' => 2002, 'file' => 'app/B.php', 'line' => 10, 'severity' => 'should_fix', 'category' => 'Simplicity', 'body' => 'Still open.', 'file_changed_in_this_push' => true,
    ]])
        ->and(reviewsG2Hydrate()[0]['file_changed_in_this_push'])->toBeFalse()
        // Approval rounds need every stored finding.
        ->and(array_column(reviewsG2Hydrate(includeResolved: true), 'comment_id'))->toBe([1001, 2002]);
});

it('keeps a decision even when its reply failed, and asks again about what a later push may solve', function () {
    reviewsG2Comment($this->review, 3003, ['resolution_reply_github_id' => 50]);
    reviewsG2Comment($this->review, 4001, ['resolution_status' => 'fixed']);
    reviewsG2Comment($this->review, 4002, ['resolution_status' => 'still_outstanding']);
    reviewsG2Comment($this->review, 4003, ['resolution_status' => 'untouched']);
    reviewsG2Comment($this->review, 4004, ['resolution_status' => 'withdrawn']);
    reviewsG2Comment($this->review, 4005, ['resolution_status' => 'still_outstanding', 'resolution_reply_github_id' => 51]);
    reviewsG2Threads();

    $hydrated = reviewsG2Hydrate();

    expect(array_column($hydrated, 'comment_id'))->toBe([4002, 4003, 4005])
        ->and(array_column($hydrated, 'already_answered'))->toBe([]);
});

it('drops the whole section and logs when GitHub cannot list the threads', function () {
    Log::spy();
    reviewsG2Comment($this->review, 1001);
    $github = mock(GitHubAppService::class);
    $github->shouldReceive('listReviewThreads')->andThrow(new RuntimeException('graphql exploded'));
    app()->instance(GitHubAppService::class, $github);

    expect(reviewsG2Hydrate())->toBe([]);
    Log::shouldHaveReceived('warning')->once();
});

it('caps the findings, dropping the oldest first', function () {
    config()->set('yak.pr_review.max_prior_findings', 2);
    foreach ([1001, 1002, 1003] as $index => $id) {
        reviewsG2Comment($this->review, $id, ['created_at' => now()->subMinutes(10 - $index)]);
    }
    reviewsG2Threads();

    expect(array_column(reviewsG2Hydrate(), 'comment_id'))->toBe([1002, 1003]);
});

/** A fixed finding and a won't-fix one, both answered by an address turn. */
function reviewsG2Answered(PrReview $review): array
{
    $fixed = reviewsG2Comment($review, 5001, ['file_path' => 'app/A.php', 'resolution_status' => 'fixed', 'resolution_reply_github_id' => 50]);
    $wontFix = reviewsG2Comment($review, 5002, ['file_path' => 'app/B.php', 'line_number' => 2, 'resolution_status' => 'wont_fix', 'resolution_reply_github_id' => 51]);
    $finding = PrReviewFinding::factory()->create(['pr_review_id' => $review->id, 'pr_review_comment_id' => $wontFix->id, 'file_path' => 'app/B.php', 'line_number' => 2, 'resolution_status' => 'wont_fix', 'lines_hash' => ReferencedLines::hash("one\ntwo\nthree", 2, 2)]);
    reviewsG2Threads();

    return [$fixed, $finding];
}

it('shows an answered fix until a review confirms it, and a won\'t-fix one only when its lines changed', function () {
    [$fixed, $finding] = reviewsG2Answered($this->review);
    $unchanged = reviewsG2Hydrate(['app/A.php'], fileAtHead: "one\ntwo\nthree");
    $changed = reviewsG2Hydrate(fileAtHead: "one\nCHANGED\nthree");

    expect(array_column($unchanged, 'comment_id'))->toBe([5001])
        ->and(array_column($changed, 'comment_id'))->toBe([5001, 5002])
        ->and(array_column($changed, 'already_answered'))->toBe([true, true])
        // Without a way to read the file the lines count as changed.
        ->and(array_column(reviewsG2Hydrate(), 'comment_id'))->toBe([5001, 5002]);

    // A won't-fix answer whose lines were never recorded keeps being raised.
    $finding->update(['lines_hash' => null]);
    $fixed->update(['resolved_in_review_id' => PrReview::factory()->create()->id]);

    expect(array_column(reviewsG2Hydrate(fileAtHead: "one\ntwo\nthree"), 'comment_id'))->toBe([5002])
        ->and($finding->refresh()->lines_hash)->toBeNull();
});

it('returns the open findings without a comment since the last whole review, under their negative id', function () {
    reviewsG2Threads();
    $finding = fn (PrReview $review, array $attributes = []): PrReviewFinding => PrReviewFinding::factory()->create(['pr_review_id' => $review->id, 'pr_url' => REVIEWS_G2_API_PR, 'severity' => 'must_fix', 'line_number' => 2, ...$attributes]);
    $finding($this->review);
    $whole = PrReview::factory()->create(['pr_url' => REVIEWS_G2_API_PR, 'review_scope' => 'full']);
    $open = $finding($whole, ['file_path' => 'app/C.php']);
    $finding($whole, ['resolution_status' => 'fixed']);
    $finding($whole, ['severity' => 'consider']);
    $wontFix = $finding($whole, ['resolution_status' => 'wont_fix', 'lines_hash' => ReferencedLines::hash("one\ntwo\nthree", 2, 2)]);

    $hydrated = reviewsG2Hydrate(['app/C.php'], fileAtHead: "one\ntwo\nthree");

    expect(array_column($hydrated, 'comment_id'))->toBe([-$open->id])
        ->and($hydrated[0])->toMatchArray(['has_no_thread' => true, 'file_changed_in_this_push' => true, 'line' => 2])
        ->and(array_column(reviewsG2Hydrate(fileAtHead: "one\nrewritten\nthree"), 'comment_id'))->toBe([-$open->id, -$wontFix->id]);
});
