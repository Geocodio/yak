<?php

namespace App\Support\Changelog;

use App\DataTransferObjects\ChangelogEntry;
use App\Enums\ChangelogKind;
use App\Support\Markdown;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

final class ChangelogEntryParser
{
    /**
     * @return list<string> plain-sentence problems; empty when the file is valid
     */
    public static function validate(string $path): array
    {
        return self::read($path)['problems'];
    }

    public static function parse(string $path, CarbonImmutable $releasedAt): ChangelogEntry
    {
        ['problems' => $problems, 'meta' => $meta, 'bullets' => $bullets] = self::read($path);

        if ($problems !== []) {
            throw new InvalidArgumentException(basename($path) . ': ' . implode(' ', $problems));
        }

        $image = $meta['image'] ?? null;

        return new ChangelogEntry(
            slug: basename($path, '.md'),
            title: $meta['title'],
            kind: ChangelogKind::from($meta['kind']),
            icon: $meta['icon'] ?? null,
            image: is_string($image) ? $image : null,
            link: isset($meta['link']) ? (string) $meta['link'] : null,
            linkLabel: isset($meta['link_label']) ? (string) $meta['link_label'] : null,
            bulletsHtml: array_map(
                fn (string $bullet): string => trim((string) preg_replace('#^<p>(.*)</p>$#s', '$1', trim(Markdown::toHtml($bullet)))),
                $bullets,
            ),
            releasedAt: $releasedAt,
        );
    }

    /**
     * @return array{problems: list<string>, meta: array<string, mixed>, bullets: list<string>}
     */
    public static function read(string $path): array
    {
        $empty = ['problems' => [], 'meta' => [], 'bullets' => []];

        if (! is_file($path)) {
            return [...$empty, 'problems' => ['The file does not exist.']];
        }

        if (! preg_match('/\A---\n(.*?)\n---\n?(.*)\z/s', str_replace("\r\n", "\n", (string) file_get_contents($path)), $matches)) {
            return [...$empty, 'problems' => ['The file has no front matter between --- lines.']];
        }

        try {
            $meta = Yaml::parse($matches[1]);
        } catch (ParseException $exception) {
            return [...$empty, 'problems' => ['The front matter is not valid YAML: ' . $exception->getMessage()]];
        }

        if (! is_array($meta)) {
            return [...$empty, 'problems' => ['The front matter is not valid YAML: it is not a list of keys.']];
        }

        // YAML turns an unquoted date into a timestamp or an integer, so the date is read as it is written.
        if (preg_match('/^released:[ \t]*(.*?)[ \t]*$/m', $matches[1], $released) === 1 && $released[1] !== '') {
            $meta['released'] = trim($released[1], '"\'');
        }

        preg_match_all('/^- (.+)$/m', $matches[2], $bulletMatches);
        $bullets = $bulletMatches[1];

        return ['problems' => self::problems($path, $meta, $bullets), 'meta' => $meta, 'bullets' => $bullets];
    }

    /**
     * @param  array<mixed>  $meta
     * @param  list<string>  $bullets
     * @return list<string>
     */
    private static function problems(string $path, array $meta, array $bullets): array
    {
        $problems = [];
        $title = $meta['title'] ?? null;
        $kind = is_string($meta['kind'] ?? null) ? ChangelogKind::tryFrom($meta['kind']) : null;

        if (preg_match('/^[a-z0-9-]+$/', basename($path, '.md')) !== 1) {
            $problems[] = 'The file name must use only lowercase letters, digits and hyphens.';
        }

        if (! is_string($title) || trim($title) === '') {
            $problems[] = 'The title is missing.';
        }

        if ($kind === null) {
            $problems[] = 'The kind must be feature or fix.';
        }

        if (is_string($title) && $kind !== null) {
            $limit = $kind === ChangelogKind::Feature ? 60 : 140;

            if (mb_strlen($title) > $limit) {
                $problems[] = "The title is longer than {$limit} characters.";
            }
        }

        if (isset($meta['released']) && ! self::isDate($meta['released'])) {
            $problems[] = 'The released date must be a Y-m-d date.';
        }

        if ($kind === ChangelogKind::Feature) {
            $icon = $meta['icon'] ?? null;

            if (! is_string($icon) || ! in_array($icon, ChangelogIcons::ALLOWED, true)) {
                $problems[] = 'A feature needs an icon from the allowed list.';
            }

            if ($bullets === [] || count($bullets) > 3) {
                $problems[] = 'A feature needs 1 to 3 bullets.';
            }

            $image = $meta['image'] ?? null;

            if ($image !== null && (! is_string($image) || $image !== basename($image))) {
                $problems[] = 'The image must be a file name without a folder.';
            } elseif ($image !== null && ! is_file(config('yak.changelog.images_path') . '/' . $image)) {
                $problems[] = 'The image does not exist in the changelog images folder.';
            }
        }

        array_push($problems, ...self::linkProblems($meta));

        if ($kind === ChangelogKind::Fix) {
            if ($bullets !== []) {
                $problems[] = 'A fix has no bullets.';
            }

            if (isset($meta['icon']) || isset($meta['image'])) {
                $problems[] = 'A fix has no icon or image.';
            }
        }

        return $problems;
    }

    /**
     * @param  array<mixed>  $meta
     * @return list<string>
     */
    private static function linkProblems(array $meta): array
    {
        $link = $meta['link'] ?? null;
        $label = $meta['link_label'] ?? null;

        if ($link === null && $label === null) {
            return [];
        }

        if ($link === null || $label === null) {
            return ['The link and the link_label go together: set both or neither.'];
        }

        $problems = [];

        if (! is_string($label) || trim($label) === '' || mb_strlen($label) > 30) {
            $problems[] = 'The link_label must be plain text of at most 30 characters.';
        }

        if (! is_string($link) || ! self::isPage($link)) {
            $problems[] = 'The link must be a path that starts with / and opens a page of the app.';
        }

        return $problems;
    }

    private static function isPage(string $path): bool
    {
        if (preg_match('#^/(?!/)[^\s\\\\]*$#', $path) !== 1) {
            return false;
        }

        try {
            Route::getRoutes()->match(Request::create($path, 'GET'));

            return true;
        } catch (HttpException) {
            return false;
        }
    }

    private static function isDate(mixed $text): bool
    {
        return is_string($text)
            && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }
}
