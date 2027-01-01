<?php

/**
 * @param  list<string>  $folders  folders or single files below tests/
 * @return array<string, string> the path below tests/ => the full path, for each PHP file
 */
function testRulePhpFiles(array $folders): array
{
    $files = [];
    foreach ($folders as $folder) {
        $path = dirname(__DIR__) . '/' . $folder;
        $found = is_file($path) ? [new SplFileInfo($path)] : new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
        foreach ($found as $file) {
            if ($file->getExtension() === 'php') {
                $files[substr($file->getPathname(), strlen(dirname(__DIR__)) + 1)] = $file->getPathname();
            }
        }
    }

    return $files;
}

/**
 * The rules of tests/README.md. Each message names the replacement.
 *
 * @param  list<string>  $folders  folders or single files below tests/
 * @param  array<string, string>  $rules  pattern => what to do instead
 * @return list<string>
 */
function brokenTestRules(array $folders, array $rules): array
{
    $broken = [];
    foreach (testRulePhpFiles($folders) as $name => $path) {
        foreach (file($path) ?: [] as $index => $line) {
            foreach ($rules as $pattern => $replacement) {
                if (preg_match($pattern, $line) === 1) {
                    $broken[] = "{$name}:" . ($index + 1) . " {$replacement}";
                }
            }
        }
    }

    return $broken;
}

/**
 * The lines where `not` stands before several values. `->not->toContain('a', 'b')` passes when only one of them is missing,
 * so a leak of the other gets through. `toHaveKeys` is safe: Pest gives it a negation of its own that checks each key.
 *
 * @return list<int>
 */
function negationsOfSeveralValues(string $code): array
{
    $tokens = array_values(array_filter(PhpToken::tokenize($code), static fn (PhpToken $token): bool => ! $token->isIgnorable()));
    $lines = [];
    foreach ($tokens as $index => $token) {
        $name = $token->text;
        if (! in_array($name, ['toContain', 'toContainEqual', 'toHaveProperties'], true)) {
            continue;
        }
        // Both `->not->name(` and `->not()->name(`.
        $before = array_map(static fn (PhpToken $previous): string => $previous->text, array_slice($tokens, max(0, $index - 4), min(4, $index)));
        if (array_slice($before, -2) !== ['not', '->'] && $before !== ['not', '(', ')', '->']) {
            continue;
        }
        // toHaveProperties takes the values as the items of its first argument, the others as their arguments.
        $isList = $name === 'toHaveProperties';
        $valueDepth = $isList ? 2 : 1;
        $depth = 0;
        $values = 1;
        for ($position = $index + 1; isset($tokens[$position]); $position++) {
            $text = $tokens[$position]->text;
            if (in_array($text, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                if (--$depth === 0) {
                    break;
                }
            } elseif ($text === ',' && $depth === $valueDepth && ! in_array($tokens[$position + 1]->text, [')', ']'], true)) {
                $values++;
            }
        }
        // A spread or a list in a variable can hold any number of values.
        $isUnknownList = $tokens[$index + 2]->is(T_ELLIPSIS) || ($isList && $tokens[$index + 2]->text !== '[');
        if ($values > 1 || $isUnknownList) {
            $lines[] = $token->line;
        }
    }

    return $lines;
}

it('finds a negated expectation of several values, also over several lines', function (): void {
    $bad = <<<'PHP'
        <?php
        expect($text)->not->toContain(
            'first',
            'second',
        );
        expect($card)->not()->toHaveProperties(['branch', 'pullRequest']);
        expect($text)->not->toContain(...$secrets);
        expect($rows)->not->toContainEqual(['id' => 1], ['id' => 2]);
        PHP;
    $good = <<<'PHP'
        <?php
        expect($text)->toContain('first', 'second')->not->toContain(implode(', ', [$first, $second]),);
        expect($card)->toHaveProperties(['branch', 'pullRequest'])->not->toHaveProperties(['title'])->not->toHaveKeys(['branch', 'title']);
        expect($rows)->not->toContainEqual(['id' => 1, 'name' => 'first']);
        PHP;

    expect(negationsOfSeveralValues($bad))->toBe([2, 6, 7, 8])
        ->and(negationsOfSeveralValues($good))->toBe([]);
});

it('checks each value on its own after not in rewritten tests', function (): void {
    $broken = [];
    foreach (testRulePhpFiles([...rewrittenTestFolders('Feature'), ...rewrittenTestFolders('Unit')]) as $name => $path) {
        foreach (negationsOfSeveralValues((string) file_get_contents($path)) as $line) {
            $broken[] = "{$name}:{$line} passes when only one value is missing, because `not` denies that all are there. Write one ->not-> check for each value.";
        }
    }

    expect($broken)->toBe([]);
});

it('keeps slow and unsteady patterns out of rewritten tests', function (): void {
    expect(brokenTestRules([...rewrittenTestFolders('Feature'), ...rewrittenTestFolders('Unit')], [
        '/(?<![\w>:$])(?:u?sleep|time_nanosleep)\(/' => 'sleeps. Move the clock with $this->travel() instead, or with freezeTestClock() in a unit test.',
        '/(?<![\w>:$])(?:time|microtime|hrtime|date)\(|new \\\\?DateTime(?:Immutable)?(?:\(\)|;)/' => 'reads the real clock. Use now(), which stands still at TEST_NOW.',
        '/allowStrayRequests\(|Http::swap\(/' => 'lets requests reach the network. Fake the answer with Http::fake() instead.',
    ]))->toBe([]);
});

it('keeps the app out of rewritten unit tests', function (): void {
    // This file names the patterns it looks for.
    expect(brokenTestRules(array_diff(rewrittenTestFolders('Unit'), ['Unit/TestRulesTest.php']), [
        '/TestCase::class|RefreshDatabase|(?<![\w>:$])(?:app|config|resolve)\(|::factory\(/' => 'needs the app, which costs 25 ms. Pass plain objects, or move the test to tests/Feature.',
    ]))->toBe([]);
});

it('makes one RSA key for all tests of a process', function (): void {
    expect(brokenTestRules(['Browser', 'Contract', 'E2e', 'Feature', 'Support'], [
        '/OPENSSL_KEYTYPE_RSA/' => 'makes an RSA key, which takes about 150 ms. Use testRsaKey() instead.',
    ]))->toBe([]);
});

it('keeps test files out of folders that Pest loads as datasets', function (): void {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__), FilesystemIterator::SKIP_DOTS));
    $broken = [];
    foreach ($files as $file) {
        if (basename($file->getPath()) === 'Datasets' && str_ends_with($file->getFilename(), 'Test.php')) {
            $broken[] = $file->getPathname() . ' sits in a folder named Datasets. Pest includes every file there when it starts, so its classes load before mutation testing can replace them. Rename the folder.';
        }
    }

    expect($broken)->toBe([]);
});
