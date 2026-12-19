<?php

use App\DataTransferObjects\PlacedReviewComments;
use App\DataTransferObjects\ReviewFinding;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\PrReviewFinding;
use App\Services\ReviewFindings\ReferencedLines;
use App\Services\ReviewFindings\ReviewFindingRecorder;
use App\Support\ReviewSuggestion;

/**
 * A suggestion that replaces lines 9 and 10 of a file, resolved the way a review resolves it.
 */
function multiLineSuggestion(): ReviewSuggestion
{
    $body = "Rename.\n\n```original\nold nine\nold ten\n```\n```suggestion\nnew nine\nnew ten\n```";
    $file = implode("\n", [...array_fill(0, 8, 'ctx'), 'old nine', 'old ten', 'ctx']);

    return ReviewSuggestion::resolve($body, 10, $file, [9 => true, 10 => true], $body);
}

it('hashes the referenced lines, ignoring line endings and trailing whitespace', function () {
    $file = "one\ntwo  \nthree\r\nfour\n";

    expect(ReferencedLines::hash($file, 2, 3))->toBe(ReferencedLines::hash("one\r\ntwo\nthree\nfour", 2, 3))
        ->and(ReferencedLines::hash($file, 2, 3))->not->toBe(ReferencedLines::hash($file, 2, 2))
        ->and(ReferencedLines::hash($file, 4))->toBe(ReferencedLines::hash("x\nx\nx\nfour", 4));
});

it('marks a finding won\'t fix and follows the inline comment, which the existing reads use', function () {
    $comment = PrReviewComment::factory()->create(['resolution_status' => null]);
    $finding = PrReviewFinding::factory()->create(['pr_review_id' => $comment->pr_review_id, 'pr_review_comment_id' => $comment->id, 'line_number' => 2, 'placement' => 'inline']);

    $finding->markWontFix("one\ntwo\nthree");

    expect($finding->fresh()->resolution_status)->toBe('wont_fix')
        ->and($finding->fresh()->lines_hash)->toBe(ReferencedLines::hash("one\ntwo\nthree", 2, 2))
        ->and($comment->fresh()->resolution_status)->toBe('wont_fix')
        ->and($finding->fresh()->isOpen())->toBeFalse();
});

it('suppresses a won\'t-fix finding until the lines it points at change', function () {
    $finding = PrReviewFinding::factory()->create(['line_number' => 2, 'start_line' => 1]);
    $finding->markWontFix("one\ntwo\nthree");
    $finding = $finding->fresh();

    expect($finding->isStillCoveredByWontFix("one\ntwo\nthree\nfour"))->toBeTrue()
        ->and($finding->isStillCoveredByWontFix("zero\none\ntwo\nthree"))->toBeFalse()
        ->and($finding->isStillCoveredByWontFix("one\nTWO\nthree"))->toBeFalse();
});

it('never suppresses a finding that was not answered with won\'t fix or has no recorded lines', function () {
    $open = PrReviewFinding::factory()->create();
    $noHash = PrReviewFinding::factory()->create(['resolution_status' => 'wont_fix', 'lines_hash' => null]);

    expect($open->isStillCoveredByWontFix('anything'))->toBeFalse()
        ->and($noHash->isStillCoveredByWontFix('anything'))->toBeFalse();
});

it('keeps the finding row in step when the comment row changes status', function () {
    $comment = PrReviewComment::factory()->create();
    $finding = PrReviewFinding::factory()->create(['pr_review_id' => $comment->pr_review_id, 'pr_review_comment_id' => $comment->id]);
    $other = PrReviewFinding::factory()->create(['pr_review_id' => $comment->pr_review_id]);

    $comment->update(['resolution_status' => 'fixed']);

    expect($finding->fresh()->resolution_status)->toBe('fixed')
        ->and($other->fresh()->resolution_status)->toBeNull();
});

it('lets the comment table hold the won\'t-fix status next to the old ones', function (string $status) {
    $comment = PrReviewComment::factory()->create(['resolution_status' => $status]);

    expect($comment->fresh()->resolution_status)->toBe($status);
})->with(['fixed', 'still_outstanding', 'untouched', 'withdrawn', 'wont_fix']);

it('scopes the open findings and treats fixed, withdrawn and won\'t fix as closed', function () {
    foreach ([null, 'still_outstanding', 'untouched', 'fixed', 'withdrawn', 'wont_fix'] as $status) {
        PrReviewFinding::factory()->create(['resolution_status' => $status]);
    }

    expect(PrReviewFinding::open()->pluck('resolution_status')->all())->toBe([null, 'still_outstanding', 'untouched']);
});

it('records fast findings with their placement and links the inline ones to their comments', function () {
    $review = PrReview::factory()->create();
    $inlineFinding = new ReviewFinding('app/A.php', 10, 'must_fix', 'Correctness', 'Inline.');
    $comment = PrReviewComment::factory()->create(['pr_review_id' => $review->id]);
    $placed = new PlacedReviewComments(
        lineComments: [['path' => 'app/A.php', 'line' => 11, 'body' => 'x']],
        lineCommentFindings: [$inlineFinding],
        suggestions: [multiLineSuggestion()],
        indexes: [1],
    );

    app(ReviewFindingRecorder::class)->recordFast($review, [
        new ReviewFinding('app/B.php', 5, 'should_fix', 'Tests', 'Body one.'),
        $inlineFinding,
        new ReviewFinding('app/C.php', 7, 'consider', 'Clean Code', 'A nit.'),
        new ReviewFinding('app/D.php', 8, 'consider', 'Clean Code', 'Cut.'),
    ], 3, $placed, [$comment]);

    $rows = $review->findings()->orderBy('id')->get();

    expect($rows->pluck('placement')->all())->toBe(['body', 'inline', 'nitpick', 'capped'])
        ->and($rows[1]->pr_review_comment_id)->toBe($comment->id)
        ->and($rows[1]->line_number)->toBe(10)
        ->and($rows[1]->start_line)->toBe(9)
        ->and($rows[1]->is_suggestion)->toBeTrue()
        ->and($rows->pluck('finding_number')->all())->toBe([1, 2, 3, null])
        ->and($rows->pluck('round')->unique()->all())->toBe([1]);
});

it('replaces the fast rows of a review when it records them again', function () {
    $review = PrReview::factory()->create();
    $findings = [new ReviewFinding('app/B.php', 5, 'should_fix', 'Tests', 'Body one.')];

    app(ReviewFindingRecorder::class)->recordFast($review, $findings, 1, new PlacedReviewComments, []);
    app(ReviewFindingRecorder::class)->recordFast($review, $findings, 1, new PlacedReviewComments, []);

    expect($review->findings()->count())->toBe(1);
});

it('stores an inline finding without a comment row when the comments could not be fetched', function () {
    $review = PrReview::factory()->create();
    $finding = new ReviewFinding('app/A.php', 10, 'must_fix', 'Correctness', 'Inline.');
    $placed = new PlacedReviewComments([['path' => 'app/A.php', 'line' => 10, 'body' => 'x']], [$finding], [ReviewSuggestion::resolve('Inline.', 10, null, [10 => true], 'Inline.')], [], [], [0]);

    app(ReviewFindingRecorder::class)->recordFast($review, [$finding], 1, $placed, []);

    $row = $review->findings()->sole();
    expect($row->placement)->toBe('inline')->and($row->pr_review_comment_id)->toBeNull();
});

it('counts the round by the pull request\'s reviews', function () {
    $first = PrReview::factory()->create(['pr_url' => 'https://github.com/acme/api/pull/1', 'repo' => 'acme/api', 'pr_number' => 1]);
    $second = PrReview::factory()->create(['pr_url' => 'https://github.com/acme/api/pull/1', 'repo' => 'acme/api', 'pr_number' => 1]);
    $elsewhere = PrReview::factory()->create(['pr_url' => 'https://github.com/acme/api/pull/2', 'repo' => 'acme/api', 'pr_number' => 2]);
    $finding = [new ReviewFinding('app/A.php', 1, 'consider', 'x', 'y')];

    foreach ([$first, $second, $elsewhere] as $review) {
        app(ReviewFindingRecorder::class)->recordFast($review, $finding, 1, new PlacedReviewComments, []);
    }

    expect($first->findings()->sole()->round)->toBe(1)
        ->and($second->findings()->sole()->round)->toBe(2)
        ->and($elsewhere->findings()->sole()->round)->toBe(1);
});
