<?php

namespace App\Services\ReviewGraphics;

use App\Support\MarkdownText;
use Closure;

/**
 * The findings table of a review, one row per file, in two forms: plain Markdown links and
 * pill images that open the comment. Items without a line are left out before anything is counted.
 */
final class FindingsTable
{
    public const MINIMUM_ITEMS = 2;

    public const MAXIMUM_ROWS = 8;

    /** Most serious first. */
    private const SEVERITY_ORDER = ['blocks' => 0, 'should_fix' => 1, 'question' => 2, 'nit' => 3];

    private const LEADS = ['blocks' => 'blocks merge', 'should_fix' => 'should fix', 'nit' => 'nit', 'question' => 'question'];

    private const COLOUR_PHRASES = [
        'blocks' => 'red blocks the merge',
        'should_fix' => 'orange should be fixed',
        'nit' => 'grey is a nit',
        'question' => 'purple is a question',
    ];

    /**
     * With `$linkComments` an item that has an inline comment links to it; every other item links to its diff line.
     *
     * @param  list<ReviewItem>  $items
     */
    public static function text(array $items, string $pullRequestUrl, bool $linkComments = false): string
    {
        $table = self::build($items);

        if ($table === null) {
            return '';
        }

        $rows = array_map(
            fn (array $row): string => '| ' . self::fileCell($row['file']) . ' | ' . implode(', ', array_map(
                fn (ReviewItem $item): string => "[L{$item->line}](" . ($linkComments && $item->commentId !== null ? self::commentUrl($pullRequestUrl, $item->commentId) : self::diffUrl($pullRequestUrl, $item)) . ') ' . self::lead($item),
                $row['items'],
            )) . ' |',
            $table['rows'],
        );

        return implode("\n", ['| File | Findings |', '| --- | --- |', ...$rows]) . self::moreFiles($table['hidden']);
    }

    /**
     * @param  list<ReviewItem>  $items
     * @param  Closure(string, string): string  $pillUrl  the image URL for a kind and a label
     */
    public static function pills(array $items, string $pullRequestUrl, string $repositoryName, string $commitSha, Closure $pillUrl): string
    {
        $table = self::build($items);

        if ($table === null) {
            return '';
        }

        $kinds = [];
        $rows = array_map(function (array $row) use ($pullRequestUrl, $repositoryName, $commitSha, $pillUrl, &$kinds): string {
            $pills = array_map(function (ReviewItem $item) use ($pullRequestUrl, $repositoryName, $commitSha, $pillUrl, &$kinds): string {
                $kinds[$item->kind] = true;
                $link = $item->commentId !== null
                    ? self::commentUrl($pullRequestUrl, $item->commentId)
                    : "https://github.com/{$repositoryName}/blob/{$commitSha}/" . implode('/', array_map('rawurlencode', explode('/', $item->file))) . "#L{$item->line}";
                $alt = ucfirst(self::lead($item)) . ", line {$item->line}";

                return '<a href="' . self::attribute($link) . '"><img src="' . self::attribute($pillUrl($item->kind, "L{$item->line}")) . '" height="20" alt="' . self::attribute($alt) . '"></a>';
            }, $row['items']);

            return '| ' . self::fileCell($row['file']) . ' | ' . implode(' ', $pills) . ' |';
        }, $table['rows']);

        $phrases = array_values(array_filter(
            self::COLOUR_PHRASES,
            fn (string $kind): bool => isset($kinds[$kind]),
            ARRAY_FILTER_USE_KEY,
        ));
        $legend = ucfirst(implode(', ', $phrases)) . '. Each one opens its comment.';

        return implode("\n", ['| File | Findings |', '| --- | --- |', ...$rows]) . self::moreFiles($table['hidden']) . "\n\n<sub>{$legend}</sub>";
    }

    /**
     * @param  list<ReviewItem>  $items
     * @return array{rows: list<array{file: string, items: list<ReviewItem>}>, hidden: int}|null
     */
    private static function build(array $items): ?array
    {
        $located = array_values(array_filter($items, self::isLocated(...)));

        if (count($located) < self::MINIMUM_ITEMS) {
            return null;
        }

        $byFile = [];
        foreach ($located as $item) {
            $byFile[$item->file][] = $item;
        }

        $rows = [];
        foreach ($byFile as $file => $fileItems) {
            usort($fileItems, fn (ReviewItem $a, ReviewItem $b): int => [self::rank($a), $a->line] <=> [self::rank($b), $b->line]);
            $rows[] = ['file' => (string) $file, 'items' => $fileItems];
        }

        usort($rows, fn (array $a, array $b): int => [self::rank($a['items'][0]), $a['file']] <=> [self::rank($b['items'][0]), $b['file']]);

        return ['rows' => array_slice($rows, 0, self::MAXIMUM_ROWS), 'hidden' => max(0, count($rows) - self::MAXIMUM_ROWS)];
    }

    /** A located item has a known kind, a line of 1 or more and a path that is not blank. */
    private static function isLocated(ReviewItem $item): bool
    {
        return isset(self::SEVERITY_ORDER[$item->kind]) && $item->line !== null && $item->line >= 1 && trim($item->file) !== '';
    }

    private static function fileCell(string $file): string
    {
        return MarkdownText::code(MarkdownText::withoutYakMarkers($file));
    }

    private static function rank(ReviewItem $item): int
    {
        return self::SEVERITY_ORDER[$item->kind];
    }

    private static function lead(ReviewItem $item): string
    {
        return self::LEADS[$item->kind];
    }

    private static function commentUrl(string $pullRequestUrl, int $commentId): string
    {
        return "{$pullRequestUrl}#discussion_r{$commentId}";
    }

    private static function diffUrl(string $pullRequestUrl, ReviewItem $item): string
    {
        return "{$pullRequestUrl}/files#diff-" . hash('sha256', $item->file) . "R{$item->line}";
    }

    private static function moreFiles(int $hidden): string
    {
        return $hidden === 0 ? '' : "\n\nand {$hidden} more " . ($hidden === 1 ? 'file' : 'files');
    }

    private static function attribute(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES);
    }
}
