<?php

use App\Services\Threads\RefreshTriggers;

test('reads the refresh map and ignores one it cannot use', function (string $yaml, array $map) {
    expect(app(RefreshTriggers::class)->parseRefreshMap($yaml, 1))->toBe($map);
})->with([
    'valid' => ["refresh:\n  composer.lock: composer install\n", ['composer.lock' => 'composer install']],
    'invalid yaml' => ["refresh: [unclosed\n  : :", []],
    'a command that is not text' => ["refresh:\n  composer.lock:\n    - one\n", []],
]);
