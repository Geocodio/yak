<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Assert;

/** The moment at which every test of a rewritten area starts: a Wednesday, far from the edge of a day, a month or a clock change. */
const TEST_NOW = '2026-03-11 10:00:00 UTC';

/** Far above what a test needs: most take 0.01 s. A slow CI machine needs up to 2.5 times what a fast one does, and must not fail a test. */
const SLOWEST_TEST_SECONDS = 6.0;

/** Stops now() at the given moment, else at the one that tests/Harness/diagnose.php asks for, else at TEST_NOW. */
function freezeTestClock(?DateTimeInterface $moment = null): void
{
    $moment ??= getenv('YAK_TEST_NOW') ?: TEST_NOW;
    Carbon::setTestNow($moment);
    CarbonImmutable::setTestNow($moment);
}

/** Processor time of this process and the programs it ran. Unlike clock time, it hardly grows on a busy machine. */
function processorSeconds(): float
{
    $seconds = 0.0;
    foreach ([0, 1] as $ownOrChildren) {
        $usage = getrusage($ownOrChildren);
        $seconds += $usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec'] + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1e6;
    }

    return $seconds;
}

function failSlowTest(float $seconds): void
{
    if ($seconds > SLOWEST_TEST_SECONDS) {
        Assert::fail(sprintf('This test used %.1f s of processor time, and the limit is %.0f s. Set up less, or test at a cheaper level. See tests/README.md.', $seconds, SLOWEST_TEST_SECONDS));
    }
}

/**
 * The folders and loose files of a test level that follow the rules in tests/README.md. None is inside another.
 *
 * @return list<string>
 */
function rewrittenTestFolders(string $level): array
{
    $tests = dirname(__DIR__);
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$tests}/{$level}", FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php') {
            $files[] = substr($file->getPathname(), strlen($tests) + 1);
        }
    }
    sort($files);

    $old = [];
    foreach (glob("{$tests}/Harness/old/*.txt") ?: [] as $area) {
        array_push($old, ...file($area, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
    }

    return chooseRewritten($files, $old);
}

/**
 * For each file that is not old: the highest folder below the level that holds nothing old, else the file itself.
 *
 * @param  list<string>  $files  paths below tests/
 * @param  list<string>  $old  folders and files below tests/
 * @return list<string>
 */
function chooseRewritten(array $files, array $old): array
{
    $holdsOld = [];
    foreach ($old as $entry) {
        for ($folder = dirname($entry); $folder !== '.'; $folder = dirname($folder)) {
            $holdsOld[$folder] = true;
        }
    }

    $chosen = [];
    foreach ($files as $file) {
        $names = explode('/', $file);
        $path = array_shift($names);
        foreach ($names as $name) {
            $path .= "/{$name}";
            if (in_array($path, $old, true)) {
                continue 2;
            }
            if (! isset($holdsOld[$path])) {
                $chosen[$path] = true;

                break;
            }
        }
    }

    return array_keys($chosen);
}
