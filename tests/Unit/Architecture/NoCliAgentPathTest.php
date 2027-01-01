<?php

use App\Services\IncusSandboxManager;

/** Agents run through the broker. None of these pieces of the command line path may come back. */
it('has no command line agent path in the app', function () {
    $app = dirname(__DIR__, 3) . '/app';
    $offenders = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($app, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $contents = (string) file_get_contents($file->getPathname());

        if (str_contains($contents, 'claude -p') || str_contains($contents, 'SandboxedAgentRunner')) {
            $offenders[] = substr($file->getPathname(), strlen($app) + 1);
        }
    }

    expect($offenders)->toBe([])
        ->and(file_exists("{$app}/Agents/SandboxedAgentRunner.php"))->toBeFalse()
        ->and(file_exists("{$app}/Jobs/Concerns/RetriesWithoutStaleSession.php"))->toBeFalse();
});

it('neither moves session transcripts nor mounts the claude directory of the host', function (string $method) {
    expect(method_exists(IncusSandboxManager::class, $method))->toBeFalse();
})->with(['pushSessionTranscript', 'pullSessionTranscript', 'configureClaudeMount', 'sessionTranscriptDir']);
