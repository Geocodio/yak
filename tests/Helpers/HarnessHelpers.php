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
 * The folders of a test level that follow the rules in tests/README.md.
 *
 * @return list<string>
 */
function rewrittenTestFolders(string $level): array
{
    $folders = array_map(static fn (string $path): string => $level . '/' . basename($path), glob(dirname(__DIR__) . "/{$level}/*", GLOB_ONLYDIR) ?: []);

    return array_values(array_diff($folders, require dirname(__DIR__) . '/Harness/old-areas.php'));
}
