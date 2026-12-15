<?php

namespace App\Support\Changelog;

use App\DataTransferObjects\ChangelogEntry;
use App\Enums\ChangelogKind;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Symfony\Component\Yaml\Yaml;

final class Changelog
{
    /**
     * Every valid entry, newest first. Invalid entries are skipped and reported.
     *
     * @return Collection<int, ChangelogEntry>
     */
    public static function entries(): Collection
    {
        $directory = (string) config('yak.changelog.path');
        $files = self::files($directory);
        $deployCommit = config('yak.version.commit');
        $version = is_string($deployCommit) ? $deployCommit : (string) max([0, ...array_map('filemtime', $files)]);

        return Cache::remember(
            'changelog:' . md5($directory) . ':' . $version,
            3600,
            fn (): Collection => collect($files)
                ->map(fn (string $file): ?ChangelogEntry => self::load($file))
                ->filter()
                ->sortBy([['releasedAt', 'desc'], ['slug', 'asc']])
                ->values(),
        );
    }

    public static function latestFeature(): ?ChangelogEntry
    {
        return self::entries()->first(fn (ChangelogEntry $entry): bool => $entry->kind === ChangelogKind::Feature);
    }

    /**
     * @return list<string> absolute paths of the entry files, README.md excluded
     */
    public static function files(string $directory): array
    {
        $files = glob(rtrim($directory, '/') . '/*.md') ?: [];

        return array_values(array_filter($files, fn (string $file): bool => basename($file) !== 'README.md'));
    }

    private static function load(string $file): ?ChangelogEntry
    {
        try {
            $slug = basename($file, '.md');

            return ChangelogEntryParser::parse($file, self::releasedAt($slug, $file));
        } catch (InvalidArgumentException $exception) {
            report($exception);

            return null;
        }
    }

    private static function releasedAt(string $slug, string $file): CarbonImmutable
    {
        preg_match('/\A---\n(.*?)\n---/s', (string) file_get_contents($file), $matches);
        $released = Yaml::parse($matches[1] ?? '')['released'] ?? null;

        return $released !== null
            ? CarbonImmutable::parse(ChangelogEntryParser::dateText($released))
            : ChangelogReleaseDates::for($slug, $file);
    }
}
