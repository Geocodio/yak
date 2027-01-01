<?php

use App\DataTransferObjects\ReviewFinding;

it('builds from a structurer array', function () {
    $finding = ReviewFinding::fromArray([
        'file' => 'tests/Foo.php',
        'line' => '140',
        'severity' => 'should_fix',
        'category' => 'Test Quality',
        'body' => "...\n\n```original\nX\n```\n```suggestion\nA\n```",
    ]);

    expect([$finding->file, $finding->line, $finding->severity, $finding->category, $finding->repeatsCommentId])
        ->toBe(['tests/Foo.php', 140, 'should_fix', 'Test Quality', null])
        ->and($finding->body)->toBe("...\n\n```original\nX\n```\n```suggestion\nA\n```");
});

it('keeps the id of the comment it repeats only when it is a positive number', function (mixed $repeats, ?int $expected) {
    $raw = ['file' => 'x', 'line' => 1, 'severity' => 'consider', 'category' => 'X', 'body' => 'b', 'repeats' => $repeats];

    expect(ReviewFinding::fromArray($raw)->repeatsCommentId)->toBe($expected);
})->with([['77', 77], [0, null], [-3, null], [null, null]]);

it('throws when a required key is missing', function (string $key) {
    $raw = ['file' => 'x', 'line' => 1, 'severity' => 'consider', 'category' => 'X', 'body' => 'b'];
    unset($raw[$key]);

    expect(fn () => ReviewFinding::fromArray($raw))->toThrow(RuntimeException::class, "Finding missing required key: {$key}");
})->with(['file', 'line', 'severity', 'category', 'body']);
