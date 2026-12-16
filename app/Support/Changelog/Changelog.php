<?php

namespace App\Support\Changelog;

use App\DataTransferObjects\ChangelogEntry;
use App\Enums\ChangelogKind;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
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

        $cached = Cache::remember(
            self::cacheKey('entries'),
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
                    'link' => $entry->link,
                    'linkLabel' => $entry->linkLabel,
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
            link: $row['link'] ?? null,
            linkLabel: $row['linkLabel'] ?? null,
            bulletsHtml: $row['bulletsHtml'],
            releasedAt: CarbonImmutable::parse($row['releasedAt']),
        ));
    }

    /**
     * The newest release time, from a small cached value so a page load need not read every entry.
     */
    public static function latestReleasedAt(): ?CarbonImmutable
    {
        $iso = Cache::remember(self::cacheKey('latest'), 3600, fn (): string => self::entries()->first()?->releasedAt->toIso8601String() ?? '');

        return $iso === '' ? null : CarbonImmutable::parse($iso);
    }

    /**
     * Names the cached value for the current deploy (or, without one, the newest file change).
     */
    private static function cacheKey(string $name): string
    {
        $directory = (string) config('yak.changelog.path');
        $deployCommit = config('yak.version.commit');
        $releasedJson = rtrim($directory, '/') . '/released.json';
        $version = is_string($deployCommit)
            ? $deployCommit
            : (string) max([0, ...array_map('filemtime', self::files($directory)), is_file($releasedJson) ? filemtime($releasedJson) : 0]);

        return "changelog:{$name}:" . md5($directory) . ':' . $version;
    }

    /**
     * Features count as unseen only after the person's last visit to the changelog, their last dismissal of the
     * popout, and the day their account was made.
     */
    public static function baselineFor(User $user): CarbonInterface
    {
        /** @var CarbonInterface $baseline */
        $baseline = collect([$user->changelog_seen_at, $user->changelog_popout_dismissed_at, $user->created_at ?? now()])
            ->filter()
            ->max();

        return $baseline;
    }

    /**
     * Features released after `$since`, newest first.
     *
     * @return Collection<int, ChangelogEntry>
     */
    public static function unseenFeatures(CarbonInterface $since): Collection
    {
        return self::entries()
            ->filter(fn (ChangelogEntry $entry): bool => $entry->kind === ChangelogKind::Feature && $entry->releasedAt->greaterThan($since))
            ->values();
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
                ? CarbonImmutable::parse($meta['released'], config('app.timezone'))
                : ChangelogReleaseDates::for($slug, $file);

            return ChangelogEntryParser::parse($file, $releasedAt);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }
}
