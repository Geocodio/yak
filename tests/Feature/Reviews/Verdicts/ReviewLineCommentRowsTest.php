<?php

use App\DataTransferObjects\ReviewFinding;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Support\ReviewLineComments;

it('records comment rows in the returned order and applies extra attributes', function () {
    $first = new ReviewFinding('src/Widget.php', 10, 'must_fix', 'Correctness', 'Something is off.');
    $second = new ReviewFinding('src/Widget.php', 12, 'should_fix', 'Correctness', 'Something is off.');
    $validLines = ['src/Widget.php' => [10 => true, 12 => true]];
    $placed = ReviewLineComments::place([$first, $second], $validLines, fn (string $path): ?string => null, '');
    $review = PrReview::factory()->create();

    $rows = ReviewLineComments::record(
        $review,
        $placed,
        [['id' => 501], ['id' => 502], ['id' => 503]],
        fn (int $index): array => ['proof_status' => "status-{$index}"],
    );

    expect($rows)->toHaveCount(2)
        ->and($rows[0])->toBeInstanceOf(PrReviewComment::class)
        ->and($rows[0]->github_comment_id)->toBe(501)
        ->and($rows[0]->line_number)->toBe(10)
        ->and($rows[0]->severity)->toBe('must_fix')
        ->and($rows[0]->proof_status)->toBe('status-0')
        ->and($rows[1]->github_comment_id)->toBe(502)
        ->and($rows[1]->proof_status)->toBe('status-1')
        ->and(PrReviewComment::where('pr_review_id', $review->id)->count())->toBe(2);
});
