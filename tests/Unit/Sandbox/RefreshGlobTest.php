<?php

use App\Services\Threads\RefreshTriggers;
use App\Services\Threads\SetupScriptHash;

/** matching() reads nothing from the services that the constructor takes. */
function globMatcher(): RefreshTriggers
{
    return (new ReflectionClass(RefreshTriggers::class))->newInstanceWithoutConstructor();
}

test('a refresh glob matches paths', function (string $glob, string $file, bool $matches) {
    expect(globMatcher()->matching([$glob => 'run'], [$file]))->toBe($matches ? ['run'] : []);
})->with([
    ['composer.lock', 'composer.lock', true],
    ['composer.lock', 'sub/composer.lock', false],
    ['composer.lock', 'composerXlock', false],
    ['database/migrations/**', 'database/migrations/2026_create.php', true],
    ['database/migrations/**', 'database/migrations/nested/dir/file.php', true],
    ['database/migrations/**', 'database/migrations_old/x', false],
    ['**/package.json', 'package.json', true],
    ['**/package.json', 'a/b/package.json', true],
    ['*.lock', 'composer.lock', true],
    ['*.lock', 'dir/composer.lock', false],
    ['file?.txt', 'file1.txt', true],
    ['file?.txt', 'file/.txt', false],
]);

test('each command runs once, in the order of the map', function () {
    $map = ['package.json' => 'npm ci', 'database/**' => 'php artisan migrate', '*.sql' => 'php artisan migrate'];

    expect(globMatcher()->matching($map, ['seed.sql', 'database/a.php', 'database/b.php', 'package.json']))->toBe(['npm ci', 'php artisan migrate']);
});

test('a setup script fingerprint is the hash of its contents, and no script has none', function () {
    expect(SetupScriptHash::forContents('echo hi'))->toBe(hash('sha256', 'echo hi'))
        ->and(SetupScriptHash::forContents(null))->toBeNull()
        ->and(SetupScriptHash::forContents(''))->toBeNull();
});
