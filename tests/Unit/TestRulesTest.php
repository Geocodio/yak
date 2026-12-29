<?php

/**
 * The rules of tests/README.md. Each message names the replacement.
 *
 * @param  list<string>  $folders
 * @param  array<string, string>  $rules  pattern => what to do instead
 * @return list<string>
 */
function brokenTestRules(array $folders, array $rules): array
{
    $broken = [];
    foreach ($folders as $folder) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__) . '/' . $folder, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            foreach (file($file->getPathname()) ?: [] as $index => $line) {
                foreach ($rules as $pattern => $replacement) {
                    if (preg_match($pattern, $line) === 1) {
                        $broken[] = "{$folder}/{$file->getFilename()}:" . ($index + 1) . " {$replacement}";
                    }
                }
            }
        }
    }

    return $broken;
}

/**
 * The lines where `not` stands before several values. `->not->toContain('a', 'b')` passes when only one of them is missing,
 * so a leak of the other gets through.
 *
 * @return list<int>
 */
function negationsOfSeveralValues(string $code): array
{
    $tokens = array_values(array_filter(PhpToken::tokenize($code), static fn (PhpToken $token): bool => ! $token->isIgnorable()));
    $lines = [];
    foreach ($tokens as $index => $token) {
        $name = $token->text;
        if (! in_array($name, ['toContain', 'toHaveKeys'], true)) {
            continue;
        }
        // Both `->not->name(` and `->not()->name(`.
        $before = array_map(static fn (PhpToken $previous): string => $previous->text, array_slice($tokens, max(0, $index - 4), min(4, $index)));
        if (array_slice($before, -2) !== ['not', '->'] && $before !== ['not', '(', ')', '->']) {
            continue;
        }
        // toContain takes the values as its arguments, toHaveKeys as the items of its first argument.
        $valueDepth = $name === 'toContain' ? 1 : 2;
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
        $isUnknownList = $tokens[$index + 2]->is(T_ELLIPSIS) || ($name === 'toHaveKeys' && $tokens[$index + 2]->text !== '[');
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
        expect($card)->not()->toHaveKeys(['branch', 'pullRequest']);
        expect($text)->not->toContain(...$secrets);
        PHP;
    $good = <<<'PHP'
        <?php
        expect($text)->toContain('first', 'second')->not->toContain(implode(', ', [$first, $second]),);
        expect($card)->toHaveKeys(['branch', 'pullRequest'])->not->toHaveKeys(['title'])->not->toHaveKey('branch', 'main');
        PHP;

    expect(negationsOfSeveralValues($bad))->toBe([2, 6, 7])
        ->and(negationsOfSeveralValues($good))->toBe([]);
});

it('checks each value on its own after not in rewritten tests', function (): void {
    $broken = [];
    foreach ([...rewrittenTestFolders('Feature'), ...rewrittenTestFolders('Unit')] as $folder) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__) . '/' . $folder, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            foreach (negationsOfSeveralValues((string) file_get_contents($file->getPathname())) as $line) {
                $broken[] = "{$folder}/{$file->getFilename()}:{$line} passes when only one value is missing, because `not` denies that all are there. Write one ->not-> check for each value.";
            }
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
    expect(brokenTestRules(rewrittenTestFolders('Unit'), [
        '/TestCase::class|RefreshDatabase|(?<![\w>:$])(?:app|config|resolve)\(|::factory\(/' => 'needs the app, which costs 25 ms. Pass plain objects, or move the test to tests/Feature.',
    ]))->toBe([]);
});

it('makes one RSA key for all tests of a process', function (): void {
    expect(brokenTestRules(['Browser', 'Contract', 'E2e', 'Feature', 'Support'], [
        '/OPENSSL_KEYTYPE_RSA/' => 'makes an RSA key, which takes about 150 ms. Use testRsaKey() instead.',
    ]))->toBe([]);
});
