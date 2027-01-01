<?php

use App\Support\ApprovalFloor;

/** @param  list<string>  $paths */
function heldFloorPaths(array $paths): array
{
    return ApprovalFloor::heldPaths(array_map(fn (string $path): array => ['filename' => $path], $paths));
}

it('holds Dockerfiles, CI, migrations, secrets, code owners and Yak review policy', function () {
    $paths = [
        'Dockerfile', 'docker/php/php.ini', '.github/workflows/ci.yml', 'database/migrations/2026_01_01_000000_x.php', 'migrations/001.sql',
        'app/Modules/Billing/migrations/x.sql', '.env.production', 'nested/dir/auth.json', '.yak/config.yml', '.yak/risk-profile.yml', 'CODEOWNERS', 'config/auth.php',
    ];

    expect(heldFloorPaths($paths))->toBe($paths);
});

it('lets ordinary files, dependency manifests and the rest of .yak through', function () {
    expect(heldFloorPaths([
        '.yak/setup.sh', '.yak/preview.yml', 'app/Http/Controllers/HomeController.php', 'resources/views/home.blade.php', 'tests/Feature/HomeTest.php',
        'composer.json', 'composer.lock', 'package.json', 'routes/web.php', 'config/billing.php', 'config/services.php', 'bootstrap/app.php',
        'app/AuthGuard.php', 'app/InvoicePolicy.php', 'app/Billing/Invoice.php',
    ]))->toBe([]);
});

it('holds a rename away from a floor path', function () {
    expect(ApprovalFloor::heldPaths([['filename' => 'docs/yak.yml', 'previous_filename' => '.yak/config.yml']]))->toBe(['.yak/config.yml']);
});

it('returns exactly the held paths from a mixed list, deduplicated', function () {
    $files = [
        ['filename' => 'app/Models/User.php'],
        ['filename' => 'Dockerfile'],
        ['filename' => 'resources/js/app.tsx'],
        ['filename' => 'docs/yak.yml', 'previous_filename' => '.yak/config.yml'],
        ['filename' => '.yak/config.yml', 'previous_filename' => 'old/config.yml'],
        ['filename' => 'composer.lock'],
    ];

    expect(ApprovalFloor::heldPaths($files))->toBe(['Dockerfile', '.yak/config.yml']);
});

it('holds the veto paths and the config floor paths, or only the patterns it is given', function () {
    config()->set('yak.pr_review.approval_veto_paths', ['veto/**']);
    config()->set('yak.pr_review.config_floor_paths', ['floor.yml']);

    expect(heldFloorPaths(['veto/a', 'floor.yml', 'other']))->toBe(['veto/a', 'floor.yml'])
        ->and(ApprovalFloor::heldPaths([['filename' => 'other'], ['filename' => 'floor.yml']], ['other']))->toBe(['other']);
});
