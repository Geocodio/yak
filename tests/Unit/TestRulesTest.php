<?php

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
    foreach ($folders as $folder) {
        $path = dirname(__DIR__) . '/' . $folder;
        $files = is_file($path) ? [new SplFileInfo($path)] : new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            foreach (file($file->getPathname()) ?: [] as $index => $line) {
                foreach ($rules as $pattern => $replacement) {
                    if (preg_match($pattern, $line) === 1) {
                        $broken[] = substr($file->getPathname(), strlen(dirname(__DIR__)) + 1) . ':' . ($index + 1) . " {$replacement}";
                    }
                }
            }
        }
    }

    return $broken;
}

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
