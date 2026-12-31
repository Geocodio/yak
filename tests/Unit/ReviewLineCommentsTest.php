<?php

use App\DataTransferObjects\ReviewFinding;
use App\Support\ReviewLineComments;

function lineCommentFinding(string $severity = 'must_fix', int $line = 10, string $file = 'src/Widget.php'): ReviewFinding
{
    return new ReviewFinding($file, $line, $severity, 'Correctness', 'Something is off.');
}

/** A finding without a suggestion fence never reads the file. */
function unreadFile(string $path): never
{
    throw new RuntimeException("read {$path}");
}

it('places a finding on a diff line as a line comment with the default label', function () {
    $finding = lineCommentFinding();

    $placed = ReviewLineComments::place([$finding], ['src/Widget.php' => [10 => true]], unreadFile(...), '');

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

    $placed = ReviewLineComments::place([$consider, $mustFix], ['src/Widget.php' => [10 => true]], unreadFile(...), '');

    expect($placed->nitpicks)->toBe([$consider])
        ->and($placed->outOfDiff)->toBe([$mustFix])
        ->and($placed->lineComments)->toBe([]);
});

it('uses a custom label', function () {
    $placed = ReviewLineComments::place(
        [lineCommentFinding('consider')],
        ['src/Widget.php' => [10 => true]],
        unreadFile(...),
        '',
        fn (ReviewFinding $finding, int $index): string => "Custom {$index} {$finding->severity}",
    );

    expect($placed->lineComments[0]['body'])->toBe("**[Custom 0 consider]**\n\nSomething is off.");
});

it('builds the whole comment body with a comment closure and leaves the labels output alone', function () {
    $finding = lineCommentFinding('should_fix');
    $validLines = ['src/Widget.php' => [10 => true]];

    $placed = ReviewLineComments::place([$finding], $validLines, unreadFile(...), '', commentFor: fn (ReviewFinding $found, string $body, int $index): string => "**Should fix.** {$body} [{$index}]");

    expect($placed->lineComments[0]['body'])->toBe('**Should fix.** Something is off. [0]')
        ->and(ReviewLineComments::place([$finding], $validLines, unreadFile(...), '')->lineComments[0]['body'])->toBe("**[Correctness · SHOULD_FIX]**\n\nSomething is off.");
});
