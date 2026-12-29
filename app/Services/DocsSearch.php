<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Pdo\Sqlite;

/**
 * Full-text search over Yak's own docs, the Markdown files in `docs/` that ship with the app. Each heading section is a row of a
 * SQLite FTS5 index, a file that the first search after a change of the docs builds.
 */
class DocsSearch
{
    public const LIMIT = 5;

    /** Files that are not pages of the docs site. EXCLUDED in docs-site/scripts/sync-docs.mjs holds the same names. */
    private const UNPUBLISHED = ['README.md', 'api-changelog.md'];

    private const MINIMUM_LENGTH = 2;

    /** Words that a question holds and that say nothing about its subject. */
    private const SMALL_WORDS = ['a', 'an', 'and', 'are', 'can', 'do', 'does', 'for', 'how', 'i', 'in', 'is', 'it', 'my', 'of', 'on', 'or', 'the', 'to', 'what', 'when', 'where', 'with', 'yak'];

    /** How many sections to read to find enough different pages. */
    private const SECTION_LIMIT = 40;

    private const MATCH_START = "\x02";

    private const MATCH_END = "\x03";

    private string $directory;

    public function __construct(?string $directory = null)
    {
        $this->directory = $directory ?? base_path('docs');
    }

    /**
     * The best section of each page that matches, best page first.
     *
     * @return list<array{title: string, heading: string, url: string, snippet: list<array{text: string, isMatch: bool}>}>
     */
    public function search(string $query): array
    {
        $words = self::words($query);

        if (mb_strlen(trim($query)) < self::MINIMUM_LENGTH || $words === []) {
            return [];
        }

        $index = $this->index();
        // A question rarely has all of its words in one section, so any of them comes second.
        $rows = $this->match($index, $words, ' ') ?: $this->match($index, $words, ' OR ');
        $pages = [];

        foreach ($rows as $row) {
            $pages[$row['page']] ??= [
                'title' => $row['title'],
                'heading' => $row['heading'],
                'url' => config('docs.base_url') . $row['page'] . '/' . ($row['anchor'] === '' ? '' : '#' . $row['anchor']),
                'snippet' => self::pieces($row['snippet']),
            ];
        }

        return array_slice(array_values($pages), 0, self::LIMIT);
    }

    /**
     * @return list<string>
     */
    private static function words(string $query): array
    {
        preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower($query), $matches);

        return array_values(array_diff($matches[0], self::SMALL_WORDS)) ?: $matches[0];
    }

    /**
     * The sections that match, in three groups with the best first in each:
     * 1. By word stem.
     * 2. By the words as they are written, where the last one may be half typed.
     * 3. By word stem, where the last one may be half typed. It finds "connecting slac", but it stands last because the start of a
     *    stem is the start of other words too, such as "set" from "settings" in "setup".
     * The groups are not ranked together: a score depends on how rare the word is in its own table, and a stem is never rarer.
     *
     * @param  non-empty-list<string>  $words  only letters and digits, so none can be an operator once quoted
     * @return list<array{page: string, title: string, heading: string, anchor: string, snippet: string}>
     */
    private function match(Sqlite $index, array $words, string $operator): array
    {
        $rows = [];

        foreach ([['stemmed', ''], ['written', '*'], ['stemmed', '*']] as [$table, $lastWordEnd]) {
            $statement = $index->prepare(<<<SQL
                select page, title, heading, anchor, snippet({$table}, 4, ?, ?, '…', 16) as snippet
                from {$table} where {$table} match ? order by bm25({$table}, 0, 10, 5, 0, 1) limit ?
                SQL);
            $statement->execute([self::MATCH_START, self::MATCH_END, '"' . implode("\"{$operator}\"", $words) . '"' . $lastWordEnd, self::SECTION_LIMIT]);
            $rows = [...$rows, ...$statement->fetchAll()];
        }

        /** @var list<array{page: string, title: string, heading: string, anchor: string, snippet: string}> */
        return $rows;
    }

    /**
     * @return list<array{text: string, isMatch: bool}>
     */
    private static function pieces(string $snippet): array
    {
        $pieces = [];

        foreach (preg_split('/(\x02[^\x03]*\x03)/', $snippet, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $piece) {
            $pieces[] = ['text' => trim($piece, self::MATCH_START . self::MATCH_END), 'isMatch' => $piece[0] === self::MATCH_START];
        }

        return $pieces;
    }

    private function index(): Sqlite
    {
        $files = array_values(array_filter(File::glob("{$this->directory}/*.md"), fn (string $file): bool => ! in_array(basename($file), self::UNPUBLISHED, true)));
        // This file counts too, because it decides what the index holds.
        $versions = array_map(fn (string $file): string => $file . File::lastModified($file) . File::size($file), [...$files, __FILE__]);
        $prefix = storage_path('framework/cache/docs-search-' . md5($this->directory));
        $path = $prefix . '-' . md5(implode('|', $versions)) . '.sqlite';

        if (! File::exists($path)) {
            $outdated = File::glob("{$prefix}-*.sqlite");
            $unfinished = "{$path}." . Str::random(16);

            try {
                $this->build($unfinished, $files);
                // A rename, so that another request never opens half an index.
                File::move($unfinished, $path);
            } finally {
                File::delete($unfinished);
            }

            File::delete(array_diff($outdated, [$path]));
        }

        return self::open($path, Sqlite::OPEN_READONLY);
    }

    private static function open(string $path, int $flags): Sqlite
    {
        return new Sqlite("sqlite:{$path}", options: [
            Sqlite::ATTR_OPEN_FLAGS => $flags,
            Sqlite::ATTR_ERRMODE => Sqlite::ERRMODE_EXCEPTION,
            Sqlite::ATTR_DEFAULT_FETCH_MODE => Sqlite::FETCH_ASSOC,
        ]);
    }

    /**
     * @param  list<string>  $files
     */
    private function build(string $path, array $files): void
    {
        $index = self::open($path, Sqlite::OPEN_READWRITE | Sqlite::OPEN_CREATE);
        $sections = array_merge(...array_map(self::sections(...), $files));

        foreach (['stemmed' => 'porter unicode61', 'written' => 'unicode61'] as $table => $tokenizer) {
            $index->exec("create virtual table {$table} using fts5(page unindexed, title, heading, anchor unindexed, body, tokenize='{$tokenizer}', prefix='2 3')");
            $index->beginTransaction();
            $insert = $index->prepare("insert into {$table} values (?, ?, ?, ?, ?)");

            foreach ($sections as $section) {
                $insert->execute($section);
            }

            $index->commit();
        }
    }

    /**
     * A page split at its headings. The text before the second heading belongs to the page itself and has no heading or anchor.
     *
     * @return list<array{string, string, string, string, string}> page, title, heading, anchor and text
     */
    private static function sections(string $file): array
    {
        $page = basename($file, '.md');
        $parts = preg_split('~<h([1-6])>(.*?)</h\1>~s', Str::markdown(File::get($file)), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $title = Str::headline($page);
        $anchors = [];
        $sections = [];

        for ($part = 1; $part < count($parts); $part += 3) {
            $heading = self::plainText($parts[$part + 1]);
            $anchor = '';

            if ($parts[$part] === '1') {
                $title = $heading;
                $heading = '';
            } else {
                $anchor = self::anchor($heading);
                $repeats = $anchors[$anchor] ?? 0;
                $anchors[$anchor] = $repeats + 1;
                $anchor .= $repeats === 0 ? '' : "-{$repeats}";
            }

            $sections[] = [$page, $title, $heading, $anchor, self::plainText($parts[$part + 2])];
        }

        return $sections;
    }

    /** The id that the docs site gives a heading. Str::slug() differs, for example for an underscore or a dash between spaces. */
    private static function anchor(string $heading): string
    {
        return str_replace(' ', '-', (string) preg_replace('/[^\p{L}\p{M}\p{N}\p{Pc}\- ]/u', '', mb_strtolower($heading)));
    }

    private static function plainText(string $html): string
    {
        // A space after each block, so that the last word of a table cell does not join the first word of the next.
        $text = strip_tags((string) preg_replace('~</(p|li|td|th|pre)>~', '$0 ', $html));

        return Str::squish(html_entity_decode($text, ENT_QUOTES | ENT_HTML5));
    }
}
