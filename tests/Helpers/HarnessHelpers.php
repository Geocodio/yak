<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/** The moment at which every test of a rewritten area starts: a Wednesday, far from the edge of a day, a month or a clock change. */
const TEST_NOW = '2026-03-11 10:00:00 UTC';

/** Stops now() at the given moment, else at the one that tests/Harness/diagnose.php asks for, else at TEST_NOW. */
function freezeTestClock(?DateTimeInterface $moment = null): void
{
    $moment ??= getenv('YAK_TEST_NOW') ?: TEST_NOW;
    Carbon::setTestNow($moment);
    CarbonImmutable::setTestNow($moment);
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

    return chooseRewritten($files, [
        ...require "{$tests}/Harness/old-areas.php",
        ...array_merge(...array_values(require "{$tests}/Harness/old-files.php")),
    ]);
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
