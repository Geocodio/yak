<?php

use App\Support\PathMatcher;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Builds a throwaway repository holding the given files, and returns the paths git
 * lists when the pathspecs are excluded.
 *
 * @param  list<string>  $paths
 * @param  list<string>  $pathspecs
 * @return list<string>
 */
function pathsLeftAfterExcluding(array $paths, array $pathspecs): array
{
    $directory = sys_get_temp_dir() . '/yak-pathspec-' . bin2hex(random_bytes(6));
    mkdir($directory);

    try {
        foreach ($paths as $path) {
            @mkdir(dirname($directory . '/' . $path), 0777, true);
            file_put_contents($directory . '/' . $path, 'x');
        }
        $git = 'git -C ' . escapeshellarg($directory);
        shell_exec("{$git} init -q && {$git} add -Af");

        $listing = (string) shell_exec("{$git} ls-files -- '.' " . implode(' ', array_map('escapeshellarg', $pathspecs)));

        return array_values(array_filter(explode("\n", $listing)));
    } finally {
        shell_exec('rm -rf ' . escapeshellarg($directory));
    }
}

const PATHSPEC_SAMPLE_PATHS = [
    'a.min.js', 'public/b.min.js', 'public/deep/er/c.min.css', 'min.js', 'src/app.js',
    'vendor/lib/x.php', 'vendor/y.php', 'src/vendor/z.php', 'node_modules/p/i.js',
    'public/build/app.js', 'public/build.js', 'public/hot', 'public/hotter', 'storage/logs/a.log',
    'storage.txt', '.idea/w.xml', '.vscode/s.json', 'docs/.idea/q.xml', 'README.md', 'app/Thing.php',
];

it('excludes the same files as the path matcher for every default exclude', function () {
    $patterns = (array) config('yak.pr_review.default_path_excludes');
    $pathspecs = [];
    foreach ($patterns as $pattern) {
        $pathspecs = [...$pathspecs, ...(PathMatcher::gitPathspecs($pattern) ?? [])];
    }

    $left = pathsLeftAfterExcluding(PATHSPEC_SAMPLE_PATHS, $pathspecs);
    $expected = array_values(array_filter(PATHSPEC_SAMPLE_PATHS, fn (string $path): bool => ! PathMatcher::matches($path, $patterns)));

    expect($left)->toEqualCanonicalizing($expected);
});

it('excludes the same files as the path matcher for each pattern form', function (string $pattern) {
    $pathspecs = PathMatcher::gitPathspecs($pattern);
    $paths = ['x', 'a/x', 'a/b/x', 'a/b/c/x', 'ax', 'a/xb', 'p/x/y', 'q/r/x/y', 'a.js', 'a/b.js', 'a/b/c.js', 'dir/y.js', 'dir/a/y.js', 'dirs/y.js', 'z/dir/y.js', 'bx', 'a1', 'ab'];

    expect($pathspecs)->not->toBeNull();

    $left = pathsLeftAfterExcluding($paths, $pathspecs);
    $expected = array_values(array_filter($paths, fn (string $path): bool => ! PathMatcher::matches($path, [$pattern])));

    expect($left)->toEqualCanonicalizing($expected);

    // Never more than the matcher: a file the pathspecs exclude is a file the matcher matches.
    foreach (array_diff($paths, $left) as $excluded) {
        expect(PathMatcher::matches($excluded, [$pattern]))->toBeTrue();
    }
})->with([
    'a slash-free name' => ['x'],
    'a slash-free glob' => ['*.js'],
    'a question mark' => ['a?'],
    'a directory with a trailing glob' => ['dir/**'],
    'an anchored file glob' => ['a/*.js'],
    'a leading double star' => ['**/x'],
    'a middle double star' => ['a/**/x'],
    'a leading double star and an extension' => ['**/*.js'],
    'a literal path' => ['a/x'],
    'a single star in a directory' => ['*/x'],
]);

it('gives no pathspec for a pattern that matches nothing and none for one it cannot express', function (string $pattern, ?array $expected) {
    expect(PathMatcher::gitPathspecs($pattern))->toBe($expected);
})->with([
    'a trailing slash' => ['dir/', []],
    'a leading slash' => ['/dir/x', []],
    'a double star inside a name' => ['a**b', null],
    'a bracket class' => ['a[bc]', null],
    'a backslash' => ['a\\b', null],
    'pathspec magic' => [':(top)x', null],
]);

it('emits both the root and any-depth forms for a slash-free pattern', function () {
    expect(PathMatcher::gitPathspecs('*.min.js'))->toBe([':(exclude,glob)*.min.js', ':(exclude,glob)**/*.min.js']);
});

it('excludes nothing for a pattern whose dot, empty or newline parts git would normalise', function (string $pattern) {
    $paths = ['b.js', 'a/b.js', 'a/x', 'x', 'src/app.js'];
    $pathspecs = PathMatcher::gitPathspecs($pattern) ?? [];

    expect(pathsLeftAfterExcluding($paths, $pathspecs))->toEqualCanonicalizing($paths)
        ->and(PathMatcher::matches('b.js', [$pattern]))->toBeFalse();
})->with([
    'a dot' => ['.'],
    'a leading dot component' => ['./b.js'],
    'a parent component' => ['a/../b.js'],
    'an empty component' => ['a//x'],
    'a dot component' => ['a/./x'],
    'a leading parent component' => ['../x'],
    'a trailing newline' => ["b.js\n"],
]);
