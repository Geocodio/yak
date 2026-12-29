<?php

use App\Ai\Agents\PullRequestNotesWriter;

it('cuts the diff to 60000 characters by shortening the largest patches', function (): void {
    $files = [
        ['filename' => 'big.php', 'status' => 'modified', 'additions' => 1, 'deletions' => 1, 'patch' => str_repeat('a', 100000)],
        ['filename' => 'small.php', 'status' => 'modified', 'additions' => 1, 'deletions' => 1, 'patch' => 'SMALL-PATCH'],
        ['filename' => 'logo.png', 'status' => 'added', 'additions' => 0, 'deletions' => 0],
    ];

    $diff = PullRequestNotesWriter::diff($files);

    expect(mb_strlen($diff))->toBeLessThanOrEqual(60000)->toBeGreaterThan(59000)
        ->and($diff)->toContain("### small.php (modified, +1 -1)\nSMALL-PATCH", '[patch cut]', '### logo.png (added, +0 -0)')
        ->and(PullRequestNotesWriter::diff([$files[1]]))->toBe("### small.php (modified, +1 -1)\nSMALL-PATCH");
});

it('leaves files out of the diff when the headings alone are too long', function (): void {
    $files = array_map(fn (int $number): array => ['filename' => str_repeat('d/', 100) . "file{$number}.php", 'status' => 'modified', 'additions' => 1, 'deletions' => 1, 'patch' => 'p'], range(1, 1000));

    $diff = PullRequestNotesWriter::diff($files);

    expect(mb_strlen($diff))->toBeLessThanOrEqual(60000)
        ->and($diff)->toMatch('/\n\n\[\d+ more files left out\]$/')
        ->toContain('file1.php')
        ->not->toContain('file1000.php');
});
