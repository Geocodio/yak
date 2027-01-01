<?php

use App\Enums\FileKind;

it('classifies a path by its kind', function (string $path, FileKind $kind) {
    expect(FileKind::forPath($path))->toBe($kind);
})->with([
    ['tests/Feature/FooTest.php', FileKind::Tests],
    ['resources/js/__tests__/a.ts', FileKind::Tests],
    ['resources/js/a.test.tsx', FileKind::Tests],
    ['app/FooTest.php', FileKind::Tests],
    ['tests/Pest.php', FileKind::Tests],
    ['docs/a.md', FileKind::Docs],
    ['README.md', FileKind::Docs],
    ['docs/logo.png', FileKind::Docs],
    ['database/migrations/x.php', FileKind::Migrations],
    ['config/app.php', FileKind::Config],
    ['.github/workflows/ci.yml', FileKind::Config],
    ['.yak/config.yml', FileKind::Config],
    ['.env.example', FileKind::Config],
    ['composer.lock', FileKind::Config],
    ['app/Foo.php', FileKind::Backend],
    ['resources/js/a.tsx', FileKind::Frontend],
    ['resources/views/a.blade.php', FileKind::Frontend],
    ['src/style.scss', FileKind::Frontend],
    ['Makefile', FileKind::Other],
    ['sub/package.json', FileKind::Other],
]);

it('labels each kind as a word', function () {
    expect(FileKind::Tests->label())->toBe('Tests')->and(FileKind::Other->label())->toBe('Other');
});
