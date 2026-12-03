<?php

use App\DataTransferObjects\ReviewFinding;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Support\ReviewLineComments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function lineCommentFinding(string $severity = 'must_fix', int $line = 10, string $file = 'src/Widget.php'): ReviewFinding
{
    return new ReviewFinding($file, $line, $severity, 'Correctness', 'Something is off.');
}

it('places a finding on a diff line as a line comment with the default label', function () {
    $finding = lineCommentFinding();

    $placed = ReviewLineComments::place([$finding], ['src/Widget.php' => [10 => true]], fn (string $path): ?string => null, '');

    expect($placed->lineComments)->toBe([[
        'path' => 'src/Widget.php',
        'line' => 10,
        'body' => "**[Correctness · MUST_FIX]**\n\nSomething is off.",
    ]])
        ->and($placed->lineCommentFindings)->toBe([$finding])
        ->and($placed->indexes)->toBe([0])
        ->and($placed->suggestions)->toHaveCount(1)
        ->and($placed->nitpicks)->toBe([])
        ->and($placed->outOfDiff)->toBe([]);
});

it('routes a consider finding outside the diff to nitpicks and others to out of diff', function () {
    $consider = lineCommentFinding('consider', 99);
    $mustFix = lineCommentFinding('must_fix', 99);

    $placed = ReviewLineComments::place([$consider, $mustFix], ['src/Widget.php' => [10 => true]], fn (string $path): ?string => null, '');

    expect($placed->nitpicks)->toBe([$consider])
        ->and($placed->outOfDiff)->toBe([$mustFix])
        ->and($placed->lineComments)->toBe([]);
});

it('uses a custom label', function () {
    $placed = ReviewLineComments::place(
        [lineCommentFinding('consider')],
        ['src/Widget.php' => [10 => true]],
        fn (string $path): ?string => null,
        '',
        fn (ReviewFinding $finding, int $index): string => "Custom {$index} {$finding->severity}",
    );

    expect($placed->lineComments[0]['body'])->toBe("**[Custom 0 consider]**\n\nSomething is off.");
});

it('records comment rows in the returned order and applies extra attributes', function () {
    $first = lineCommentFinding('must_fix', 10);
    $second = lineCommentFinding('should_fix', 12);
    $validLines = ['src/Widget.php' => [10 => true, 12 => true]];
    $placed = ReviewLineComments::place([$first, $second], $validLines, fn (string $path): ?string => null, '');
    $review = PrReview::factory()->create();

    $rows = ReviewLineComments::record(
        $review,
        $placed,
        [['id' => 501], ['id' => 502]],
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

it('builds the whole comment body with a comment closure and leaves the labels output alone', function () {
    $finding = lineCommentFinding('should_fix');
    $validLines = ['src/Widget.php' => [10 => true]];

    $placed = ReviewLineComments::place([$finding], $validLines, fn (string $path): ?string => null, '', commentFor: fn (ReviewFinding $found, string $body, int $index): string => "**Should fix.** {$body} [{$index}]");

    expect($placed->lineComments[0]['body'])->toBe('**Should fix.** Something is off. [0]')
        ->and(ReviewLineComments::place([$finding], $validLines, fn (string $path): ?string => null, '')->lineComments[0]['body'])->toBe("**[Correctness · SHOULD_FIX]**\n\nSomething is off.");
});
