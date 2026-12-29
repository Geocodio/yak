<?php

/**
 * Shared by the two measuring scripts in this folder. See tests/README.md.
 */

namespace Tests\Harness;

use DOMDocument;
use DOMElement;
use RuntimeException;
use Symfony\Component\Process\Process;

require_once __DIR__ . '/../../vendor/autoload.php';

const ROOT = __DIR__ . '/../..';

/** Ends the script as failed: exit() with a text would report success. */
function stop(string $message): never
{
    fwrite(STDERR, $message);
    exit(1);
}

/**
 * Splits `path path --name=value --flag` into paths and options.
 *
 * @param  list<string>  $arguments
 * @return array{0: list<string>, 1: array<string, string>}
 */
function readArguments(array $arguments): array
{
    $paths = [];
    $options = [];
    foreach (array_slice($arguments, 1) as $argument) {
        if (str_starts_with($argument, '--')) {
            [$name, $value] = [...explode('=', substr($argument, 2), 2), '1'];
            $options[$name] = $value;
        } else {
            $paths[] = $argument;
        }
    }

    return [$paths, $options];
}

/**
 * @param  list<string>  $arguments
 * @param  array<string, string>  $environment
 */
function pest(array $arguments, array $environment = [], ?float $timeout = 600): Process
{
    return new Process([PHP_BINARY, 'vendor/bin/pest', '--compact', '--colors=never', ...$arguments], ROOT, $environment, null, $timeout);
}

/**
 * Makes a process use fake disks of its own, as a worker of `--parallel` does.
 *
 * @return array<string, string>
 */
function worker(int|string $number): array
{
    return ['LARAVEL_PARALLEL_TESTING' => '1', 'TEST_TOKEN' => "harness{$number}"];
}

/**
 * @return array<string, array{file: string, seconds: float, assertions: int, result: string}> by the file and name of the test
 */
function readReport(string $path): array
{
    // Pest writes the control characters of a dataset into the XML as they are, which no parser accepts.
    $xml = preg_replace('/[^\x09\x0A\x0D\x20-\x{D7FF}\x{E000}-\x{FFFD}]/u', '?', mb_scrub((string) file_get_contents($path)));
    $xml = preg_replace('/&#(?:x0*(?:[0-8bcef]|1[0-9a-f])|0*(?:[0-8]|1[124-9]|2\d|3[01]));/i', '?', (string) $xml);
    $document = new DOMDocument;
    if ($xml === '' || ! @$document->loadXML((string) $xml)) {
        throw new RuntimeException("Pest left no readable report in {$path}.");
    }

    $tests = [];
    /** @var DOMElement $case */
    foreach ($document->getElementsByTagName('testcase') as $case) {
        $file = str_replace(realpath(ROOT) . '/', '', explode('::', $case->getAttribute('file'))[0]);
        $key = $file . ' > ' . $case->getAttribute('name');
        for ($copy = 2; isset($tests[$key]); $copy++) {
            $key = $file . ' > ' . $case->getAttribute('name') . " #{$copy}";
        }
        $tests[$key] = [
            'file' => $file,
            'seconds' => (float) $case->getAttribute('time'),
            'assertions' => (int) $case->getAttribute('assertions'),
            'result' => match (true) {
                $case->getElementsByTagName('failure')->length > 0, $case->getElementsByTagName('error')->length > 0 => 'failed',
                $case->getElementsByTagName('skipped')->length > 0 => 'skipped',
                default => 'passed',
            },
        ];
    }

    return $tests;
}

/** @param non-empty-list<float> $numbers */
function percentile(array $numbers, float $share): float
{
    sort($numbers);

    return $numbers[(int) floor((count($numbers) - 1) * $share)];
}

/** @param array<string, mixed> $report */
function saveJson(array $report, ?string $path): void
{
    if ($path !== null) {
        file_put_contents($path, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
    }
}
