<?php

namespace App\Services\Threads;

use App\Models\Artifact;
use App\Models\Thread;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Reads the shared pages of an idea: the title a page gives itself, the four parts of "Where we are", and the text of the
 * request. The agent wrote these files, so only plain text and web links leave this class.
 *
 * @phpstan-type IdeaPoint array{text: string, url: ?string}
 * @phpstan-type IdeaParts array{decided: list<IdeaPoint>, open: list<IdeaPoint>, looked: list<IdeaPoint>, tested: list<IdeaPoint>}
 * @phpstan-type IdeaPage array{title: ?string, parts: ?IdeaParts, isGone: bool}
 */
final class IdeaPages
{
    /** What the person has read before a ticket or a build starts from it. */
    public const string REQUEST = 'build.md';

    public const string SUMMARY = 'where-are-we.html';

    private const array PARTS = ['decided', 'open', 'looked', 'tested'];

    private const int MAX_BYTES = 1_048_576;

    private const int MAX_POINTS = 200;

    /**
     * What the idea's screen knows of one shared file beside its versions. A version never changes, so what was read is kept.
     *
     * @param  Artifact  $file  With its versions loaded
     * @return IdeaPage
     */
    public static function read(Artifact $file): array
    {
        $path = self::path($file);

        if (! Storage::disk('artifacts')->exists($path)) {
            return ['title' => null, 'parts' => null, 'isGone' => true];
        }

        if (strtolower(pathinfo((string) $file->filename, PATHINFO_EXTENSION)) !== 'html') {
            return ['title' => null, 'parts' => null, 'isGone' => false];
        }

        $read = Cache::remember("idea-page:{$file->public_id}:{$file->currentVersion()}", now()->addWeek(), fn (): array => self::parse($path, $file->filename === self::SUMMARY));

        return [...$read, 'isGone' => false];
    }

    /**
     * One request for each build: `build.md`, or `build-<name>.md` when the idea needs more than one.
     *
     * @return list<Artifact>
     */
    public static function requestsOf(Thread $idea): array
    {
        return array_values(Artifact::query()->shared()->whereIn('yak_task_id', $idea->tasks()->select('id'))->where('filename', 'like', 'build%')->with('versions')->latest('id')->get()
            ->filter(fn (Artifact $file): bool => self::isRequest((string) $file->filename))
            ->unique('filename')
            ->all());
    }

    public static function isRequest(string $filename): bool
    {
        return preg_match('/^build(-[a-z0-9-]+)?\.md$/', $filename) === 1;
    }

    public static function text(Artifact $file): ?string
    {
        return Storage::disk('artifacts')->get(self::path($file));
    }

    /** The same bytes that the browser gets for the current version. */
    private static function path(Artifact $file): string
    {
        $kept = $file->versionPath($file->currentVersion());

        return $file->hasKeptVersion($file->currentVersion()) && Storage::disk('artifacts')->exists($kept) ? $kept : (string) $file->disk_path;
    }

    /**
     * @return array{title: ?string, parts: ?IdeaParts}
     */
    private static function parse(string $path, bool $hasParts): array
    {
        $disk = Storage::disk('artifacts');

        if ($disk->size($path) > self::MAX_BYTES) {
            return ['title' => null, 'parts' => null];
        }

        $page = HTMLDocument::createFromString((string) $disk->get($path), LIBXML_NOERROR, 'UTF-8');
        $title = Str::limit(Str::squish((string) $page->title), 120);

        return ['title' => $title === '' ? null : $title, 'parts' => $hasParts ? self::parts($page) : null];
    }

    /**
     * Null for a page without the agreed form, which then shows as it is. A part with words outside its list counts as
     * another form too: a count that leaves something out is worse than none.
     *
     * @return IdeaParts|null
     */
    private static function parts(HTMLDocument $page): ?array
    {
        $parts = [];

        foreach (self::PARTS as $part) {
            $section = $page->querySelector("[data-yak-part=\"{$part}\"]");

            if ($section === null) {
                return null;
            }

            $points = [];
            $items = $section->querySelectorAll('li');

            // A page request reads this, so an endless list is refused before its words are read.
            if ($items->length > self::MAX_POINTS) {
                return null;
            }

            foreach ($items as $item) {
                if ($item->parentElement?->closest('li') !== null) {
                    continue;
                }

                $text = Str::limit(Str::squish((string) $item->textContent), 500);

                if ($text !== '') {
                    $points[] = ['text' => $text, 'url' => self::link($item)];
                }
            }

            if (self::hasOtherWords($section)) {
                return null;
            }

            $parts[$part] = $points;
        }

        /** @var IdeaParts $parts */
        return $parts;
    }

    private static function hasOtherWords(Element $section): bool
    {
        $words = $section->cloneNode(true);

        if (! $words instanceof Element) {
            return false;
        }

        foreach ($words->querySelectorAll('h1, h2, h3, h4, h5, h6, script, style, li') as $known) {
            $known->remove();
        }

        return Str::squish((string) $words->textContent) !== '';
    }

    private static function link(Element $item): ?string
    {
        $address = trim((string) $item->querySelector('a[href]')?->getAttribute('href'));

        return preg_match('#^https?://#i', $address) === 1 ? $address : null;
    }
}
