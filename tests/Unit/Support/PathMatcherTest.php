<?php

use App\Support\PathMatcher;

it('matches a path against any of the globs', function (string $path, array $patterns, bool $expected) {
    expect(PathMatcher::matches($path, $patterns))->toBe($expected);
})->with([
    'a tree' => ['vendor/laravel/framework/src/Str.php', ['vendor/**'], true],
    'outside the tree' => ['app/Services/Foo.php', ['vendor/**'], false],
    'the tree only at the root' => ['app/vendor/a.php', ['vendor/**'], false],
    'a nested tree' => ['public/build/app.abc.js', ['public/build/**'], true],
    'the second of three' => ['node_modules/react/index.js', ['vendor/**', 'node_modules/**', '*.lock'], true],
    'the last of three' => ['composer.lock', ['vendor/**', 'node_modules/**', '*.lock'], true],
    'none of three' => ['src/index.ts', ['vendor/**', 'node_modules/**', '*.lock'], false],
    'no patterns' => ['app/Foo.php', [], false],
    'a name at any depth' => ['app/deep/nested.min.js', ['*.min.js'], true],
    'one star stays in its folder' => ['app/a/b.php', ['app/*.php'], false],
    'a question mark is one character' => ['a1.js', ['a?.js'], true],
    'a question mark is not two' => ['a12.js', ['a?.js'], false],
    'a question mark is not a slash' => ['a/b', ['a?b'], false],
]);

it('compiles a glob into a reusable matcher', function () {
    $matcher = PathMatcher::compile('app/**/*.php');

    expect($matcher('app/Models/User.php'))->toBeTrue()
        ->and($matcher('docs/a.md'))->toBeFalse()
        ->and(PathMatcher::compile('*.js')('public/x.js'))->toBeTrue();
});

it('treats the regex delimiter and other regex characters in a glob literally', function () {
    set_error_handler(fn (int $level, string $message) => throw new ErrorException($message));

    try {
        expect(PathMatcher::matches('a#b', ['a#b']))->toBeTrue()
            ->and(PathMatcher::matches('axb', ['a#b']))->toBeFalse()
            ->and(PathMatcher::matches('a{1}-b=c', ['a{1}-b=c']))->toBeTrue()
            ->and(PathMatcher::matches('a1', ['a{1}']))->toBeFalse();
    } finally {
        restore_error_handler();
    }
});

it('returns null from a compiled unanchored glob when the full-path match fails', function () {
    $matcher = PathMatcher::compile(str_repeat('*a', 12) . '*b');
    $limit = ini_get('pcre.backtrack_limit');
    $jit = ini_get('pcre.jit');
    ini_set('pcre.jit', '0');
    ini_set('pcre.backtrack_limit', '1000');

    try {
        expect($matcher(str_repeat('a', 60) . 'bc'))->toBeNull();
    } finally {
        ini_set('pcre.jit', $jit);
        ini_set('pcre.backtrack_limit', $limit);
    }
});

it('throws instead of reporting no match when a glob cannot be evaluated', function () {
    $limit = ini_get('pcre.backtrack_limit');
    $jit = ini_get('pcre.jit');
    ini_set('pcre.jit', '0');
    ini_set('pcre.backtrack_limit', '1000');

    try {
        PathMatcher::matches(str_repeat('a', 60) . 'bc', [str_repeat('*a', 12) . '*b']);
    } finally {
        ini_set('pcre.jit', $jit);
        ini_set('pcre.backtrack_limit', $limit);
    }
})->throws(RuntimeException::class, 'Could not evaluate glob');
