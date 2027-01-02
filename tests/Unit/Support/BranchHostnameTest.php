<?php

use App\Support\BranchHostname;

it('sanitizes to lowercase letters, digits and single inner hyphens', function (string $raw, string $expected) {
    expect(BranchHostname::sanitize($raw))->toBe($expected);
})->with([
    ['Feat/Tailwind_V4-Upgrade', 'feat-tailwind-v4-upgrade'],
    ['---foo///bar---', 'foo-bar'],
]);

// Exact names: a preview keeps its address only while the label and both hashes stay the same.
it('builds the hostname, cut with a stable hash to fit the label and the reserve', function (string $branch, int $reserve, string $plain, string $collision) {
    $arguments = ['example-repo', $branch, 'yak.example.com', ...($reserve === 0 ? [] : [$reserve])];

    expect(BranchHostname::build(...$arguments))->toBe("{$plain}.yak.example.com")
        ->and(BranchHostname::withCollisionSuffix(...$arguments))->toBe("{$collision}.yak.example.com");
})->with([
    'short' => ['feat/x', 0, 'example-repo-feat-x', 'example-repo-feat-x-f5c0'],
    'exactly 63' => [str_repeat('a', 50), 0, 'example-repo-' . str_repeat('a', 50), 'example-repo-' . str_repeat('a', 38) . '-b09f4d-c8ba'],
    'long' => [str_repeat('a', 80), 0, 'example-repo-' . str_repeat('a', 43) . '-56baf0', 'example-repo-' . str_repeat('a', 38) . '-56baf0-3ad7'],
    'long with a reserve' => [str_repeat('a', 80), 5, 'example-repo-' . str_repeat('a', 38) . '-56baf0', 'example-repo-' . str_repeat('a', 33) . '-56baf0-3ad7'],
]);

it('never leaves a double or trailing dash when the cut lands on a dash', function () {
    foreach (range(50, 70) as $length) {
        $branch = str_repeat('a', $length - 12) . '-b-' . str_repeat('c', 20);
        [$label] = explode('.', BranchHostname::build('example-repo', $branch, 'yak.example.com'), 2);

        expect($label)->not->toContain('--')->and($label)->not->toEndWith('-')->and(strlen($label))->toBeLessThanOrEqual(63);
    }
});
