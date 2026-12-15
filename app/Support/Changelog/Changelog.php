<?php

namespace App\Support\Changelog;

use App\DataTransferObjects\ChangelogEntry;
use App\Enums\ChangelogKind;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Throwable;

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
        $releasedJson = rtrim($directory, '/') . '/released.json';
        $version = is_string($deployCommit)
            ? $deployCommit
            : (string) max([0, ...array_map('filemtime', $files), is_file($releasedJson) ? filemtime($releasedJson) : 0]);

        $cached = Cache::remember(
            'changelog:' . md5($directory) . ':' . $version,
            3600,
            fn (): array => collect($files)
                ->map(fn (string $file): ?ChangelogEntry => self::load($file))
                ->filter()
                ->sortBy([['releasedAt', 'desc'], ['slug', 'asc']])
                ->map(fn (ChangelogEntry $entry): array => [
                    'slug' => $entry->slug,
                    'title' => $entry->title,
                    'kind' => $entry->kind->value,
                    'icon' => $entry->icon,
                    'image' => $entry->image,
                    'bulletsHtml' => $entry->bulletsHtml,
                    'releasedAt' => $entry->releasedAt->toIso8601String(),
                ])
                ->values()
                ->all(),
        );

        // The cache holds plain arrays: a serializing store cannot bring objects back.
        return collect($cached)->map(fn (array $row): ChangelogEntry => new ChangelogEntry(
            slug: $row['slug'],
            title: $row['title'],
            kind: ChangelogKind::from($row['kind']),
            icon: $row['icon'],
            image: $row['image'],
            bulletsHtml: $row['bulletsHtml'],
            releasedAt: CarbonImmutable::parse($row['releasedAt']),
        ));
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
            ['problems' => $problems, 'meta' => $meta] = ChangelogEntryParser::read($file);

            if ($problems !== []) {
                throw new InvalidArgumentException(basename($file) . ': ' . implode(' ', $problems));
            }

            $slug = basename($file, '.md');
            $releasedAt = isset($meta['released'])
                ? CarbonImmutable::parse(ChangelogEntryParser::dateText($meta['released']), config('app.timezone'))
                : ChangelogReleaseDates::for($slug, $file);

            return ChangelogEntryParser::parse($file, $releasedAt);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }
}
