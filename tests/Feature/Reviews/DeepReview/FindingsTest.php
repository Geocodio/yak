<?php

use App\DataTransferObjects\PlacedReviewComments;
use App\DataTransferObjects\ReviewFinding;
use App\Enums\RepositoryPermission;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\PrReviewFinding;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ReviewFindings\ReferencedLines;
use App\Services\ReviewFindings\ReviewFindingRecorder;
use App\Support\ReviewSuggestion;

it('marks a finding won\'t fix, follows its comment and suppresses it until its lines change', function () {
    $comment = PrReviewComment::factory()->create(['resolution_status' => null]);
    $finding = PrReviewFinding::factory()->create(['pr_review_id' => $comment->pr_review_id, 'pr_review_comment_id' => $comment->id, 'start_line' => 1, 'line_number' => 2, 'placement' => 'inline']);

    expect($finding->isStillCoveredByWontFix('anything'))->toBeFalse();

    $finding->markWontFix("one\ntwo\nthree");
    $finding = $finding->fresh();

    expect($finding)->resolution_status->toBe('wont_fix')->lines_hash->toBe(ReferencedLines::hash("one\ntwo\nthree", 1, 2))
        ->and($finding->isOpen())->toBeFalse()
        ->and($comment->fresh()->resolution_status)->toBe('wont_fix')
        ->and($finding->isStillCoveredByWontFix("one\ntwo\nthree\nfour"))->toBeTrue()
        ->and($finding->isStillCoveredByWontFix("zero\none\ntwo\nthree"))->toBeFalse()
        ->and($finding->isStillCoveredByWontFix("one\nTWO\nthree"))->toBeFalse()
        ->and(PrReviewFinding::factory()->create(['resolution_status' => 'wont_fix', 'lines_hash' => null])->isStillCoveredByWontFix('anything'))->toBeFalse();
});

it('keeps the finding row in step with its comment, and counts fixed, withdrawn and won\'t fix as closed', function () {
    $comment = PrReviewComment::factory()->create();
    $finding = PrReviewFinding::factory()->create(['pr_review_id' => $comment->pr_review_id, 'pr_review_comment_id' => $comment->id]);
    $other = PrReviewFinding::factory()->create(['pr_review_id' => $comment->pr_review_id]);

    foreach (['still_outstanding', 'untouched', 'fixed', 'withdrawn', 'wont_fix'] as $status) {
        $comment->update(['resolution_status' => $status]);

        expect($comment->fresh()->resolution_status)->toBe($status)->and($finding->fresh()->resolution_status)->toBe($status);
    }

    expect($other->fresh()->resolution_status)->toBeNull();

    PrReviewFinding::query()->delete();
    foreach ([null, 'still_outstanding', 'untouched', 'fixed', 'withdrawn', 'wont_fix'] as $status) {
        PrReviewFinding::factory()->create(['resolution_status' => $status]);
    }

    expect(PrReviewFinding::open()->pluck('resolution_status')->all())->toBe([null, 'still_outstanding', 'untouched']);
});

it('calls only an optional remark that asks nothing a nit', function () {
    expect(PrReviewFinding::factory()->severity('consider')->make()->isNit())->toBeTrue()
        ->and(PrReviewFinding::factory()->severity('should_fix')->make()->isNit())->toBeFalse()
        ->and(PrReviewFinding::factory()->question()->make()->isNit())->toBeFalse();
});

it('records the first review\'s findings with their placement, and replaces them when it records again', function () {
    $review = PrReview::factory()->create();
    $inline = new ReviewFinding('app/A.php', 10, 'must_fix', 'Correctness', 'Inline.');
    $comment = PrReviewComment::factory()->create(['pr_review_id' => $review->id]);
    // A suggestion that replaces lines 9 and 10, resolved the way a review resolves it.
    $body = "Rename.\n\n```original\nold nine\nold ten\n```\n```suggestion\nnew nine\nnew ten\n```";
    $suggestion = ReviewSuggestion::resolve($body, 10, implode("\n", [...array_fill(0, 8, 'ctx'), 'old nine', 'old ten', 'ctx']), [9 => true, 10 => true], $body);
    $placed = new PlacedReviewComments(lineComments: [['path' => 'app/A.php', 'line' => 11, 'body' => 'x']], lineCommentFindings: [$inline], suggestions: [$suggestion], indexes: [1]);
    $findings = [
        new ReviewFinding('app/B.php', 5, 'should_fix', 'Tests', 'Body one.'),
        $inline,
        new ReviewFinding('app/C.php', 7, 'consider', 'Clean Code', 'A nit.'),
        new ReviewFinding('app/D.php', 8, 'consider', 'Clean Code', 'Cut.'),
    ];

    app(ReviewFindingRecorder::class)->recordFast($review, $findings, 3, $placed, [$comment]);
    app(ReviewFindingRecorder::class)->recordFast($review, $findings, 3, $placed, [$comment]);

    $rows = $review->findings()->orderBy('id')->get();

    expect($rows->pluck('placement')->all())->toBe(['body', 'inline', 'nitpick', 'capped'])
        ->and($rows[1])->pr_review_comment_id->toBe($comment->id)->line_number->toBe(10)->start_line->toBe(9)->is_suggestion->toBeTrue()
        ->and($rows->pluck('finding_number')->all())->toBe([1, 2, 3, null])
        ->and($rows->pluck('round')->unique()->all())->toBe([1]);
});

it('stores an inline finding without a comment row when the comments could not be fetched', function () {
    $review = PrReview::factory()->create();
    $finding = new ReviewFinding('app/A.php', 10, 'must_fix', 'Correctness', 'Inline.');
    $placed = new PlacedReviewComments([['path' => 'app/A.php', 'line' => 10, 'body' => 'x']], [$finding], [ReviewSuggestion::resolve('Inline.', 10, null, [10 => true], 'Inline.')], [], [], [0]);

    app(ReviewFindingRecorder::class)->recordFast($review, [$finding], 1, $placed, []);

    expect($review->findings()->sole())->placement->toBe('inline')->pr_review_comment_id->toBeNull();
});

it('counts the round by the pull request\'s reviews', function () {
    $pullRequest = fn (int $number): PrReview => PrReview::factory()->create(['pr_url' => "https://github.com/acme/api/pull/{$number}", 'repo' => 'acme/api', 'pr_number' => $number]);
    $reviews = [$pullRequest(1), $pullRequest(1), $pullRequest(2)];

    foreach ($reviews as $review) {
        app(ReviewFindingRecorder::class)->recordFast($review, [new ReviewFinding('app/A.php', 1, 'consider', 'x', 'y')], 1, new PlacedReviewComments, []);
    }

    expect(array_map(fn (PrReview $review): int => $review->findings()->sole()->round, $reviews))->toBe([1, 2, 1]);
});

it('shows the comments and findings of a repository only to who may open it, and to jobs', function () {
    askGitHubWhoOpensRepositories();
    $repository = Repository::factory()->create(['slug' => 'acme/secret', 'github_full_name' => 'acme/secret']);
    $member = User::factory()->create();
    letOpen($repository, RepositoryPermission::Read, $member);
    $review = PrReview::factory()->create(['repo' => 'acme/secret', 'yak_task_id' => YakTask::factory()->create(['repo' => 'acme/secret'])]);
    PrReviewComment::factory()->create(['pr_review_id' => $review->id]);
    PrReviewFinding::factory()->create(['pr_review_id' => $review->id, 'repo' => 'acme/secret']);
    $seen = fn (): array => [PrReviewComment::count(), PrReviewFinding::count()];

    expect($seen())->toBe([1, 1]);

    $this->actingAs($member);
    expect($seen())->toBe([1, 1]);

    $this->actingAs(User::factory()->create());
    expect($seen())->toBe([0, 0]);
});
