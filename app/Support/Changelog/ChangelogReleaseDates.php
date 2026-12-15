<?php

namespace App\Support\Changelog;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Process;

/**
 * Resolves when a changelog entry was released: the `released.json` written at
 * build time, else the commit that added the file, else the file's mtime.
 */
final class ChangelogReleaseDates
{
    /** @var array<string, CarbonImmutable> */
    private static array $gitDates = [];

    public static function for(string $slug, string $path): CarbonImmutable
    {
        return self::resolve($slug, $path)->setTimezone((string) config('app.timezone'));
    }

    private static function resolve(string $slug, string $path): CarbonImmutable
    {
        $releasedJson = dirname($path) . '/released.json';

        if (is_file($releasedJson)) {
            $dates = json_decode((string) file_get_contents($releasedJson), true);

            if (is_array($dates) && is_string($dates[$slug] ?? null)) {
                return CarbonImmutable::parse($dates[$slug]);
            }
        }

        return self::$gitDates[$path] ??= self::fromGit($path)
            ?? CarbonImmutable::createFromTimestamp((int) filemtime($path));
    }

    private static function fromGit(string $path): ?CarbonImmutable
    {
        if (! file_exists(base_path('.git'))) {
            return null;
        }

        $result = Process::path(base_path())->run(
            ['git', 'log', '--first-parent', '--diff-filter=A', '--format=%cI', '--reverse', '--', $path],
        );
        $firstLine = trim(strtok($result->output(), "\n") ?: '');

        return $result->successful() && $firstLine !== '' ? CarbonImmutable::parse($firstLine) : null;
    }
}
