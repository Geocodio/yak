<?php

use App\DataTransferObjects\PullRequestChangeReport;
use App\Enums\FileKind;

it('sums files and lines per kind', function () {
    $report = PullRequestChangeReport::fromFiles([
        ['filename' => 'app/A.php', 'additions' => 10, 'deletions' => 2],
        ['filename' => 'app/B.php', 'additions' => 5, 'deletions' => 0],
        ['filename' => 'tests/Feature/ATest.php', 'additions' => 30, 'deletions' => 0],
    ]);

    expect($report->fileCount)->toBe(3)->and($report->additions)->toBe(45)->and($report->deletions)->toBe(2)
        ->and($report->kinds)->toHaveCount(2)
        ->and($report->kinds[0])->toMatchArray(['kind' => FileKind::Tests, 'files' => 1, 'additions' => 30])
        ->and($report->kinds[1])->toMatchArray(['kind' => FileKind::Backend, 'files' => 2, 'additions' => 15, 'deletions' => 2]);
});

it('counts a renamed file once under its new path', function () {
    $report = PullRequestChangeReport::fromFiles([
        ['filename' => 'docs/new.md', 'previous_filename' => 'app/old.php', 'status' => 'renamed', 'additions' => 0, 'deletions' => 0],
    ]);

    expect($report->fileCount)->toBe(1)->and($report->kinds[0]['kind'])->toBe(FileKind::Docs);
});

it('is empty without files', function () {
    $report = PullRequestChangeReport::fromFiles([]);

    expect($report->fileCount)->toBe(0)->and($report->kinds)->toBe([]);
});
