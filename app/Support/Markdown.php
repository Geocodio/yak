<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Agent-authored text (PR bodies, run summaries, review findings, log
 * messages) arrives as Markdown. This centralizes the two ways the
 * dashboard shows it: rendered to HTML, or flattened to plain text for
 * places that only have room for one line.
 */
class Markdown
{
    /**
     * Render Markdown to HTML with embedded HTML and unsafe links stripped.
     *
     * @param  bool  $hasLines  whether each block says in `data-line` where it starts in the source
     */
    public static function toHtml(?string $markdown, bool $hasLines = false): string
    {
        $markdown = (string) $markdown;

        if (trim($markdown) === '') {
            return '';
        }

        // A comment names a line by its number, so blank lines at the start count.
        $markdown = $hasLines ? $markdown : trim($markdown);

        return Str::markdown($markdown, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ], $hasLines ? [new SourceLines] : []);
    }

    /**
     * Render a one-line title the way GitHub shows a pull request title: code spans become `<code>`, and every
     * other character is escaped and kept as typed, so `__init__.py` or `Array<string>` stay intact and no link
     * appears. Whitespace runs become one space.
     */
    public static function titleToHtml(?string $title): string
    {
        $title = trim((string) preg_replace('/\s+/u', ' ', (string) $title));
        $html = '';
        $offset = 0;

        preg_match_all('/(?<!`)(`+)(?!`)(.+?)(?<!`)\1(?!`)/u', $title, $spans, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        foreach ($spans as $span) {
            [$whole, $start] = $span[0];
            $code = $span[2][0];
            $code = str_starts_with($code, ' ') && str_ends_with($code, ' ') && trim($code) !== '' ? substr($code, 1, -1) : $code;
            $html .= e(substr($title, $offset, $start - $offset)) . '<code>' . e($code) . '</code>';
            $offset = $start + strlen($whole);
        }

        return $html . e(substr($title, $offset));
    }

    /**
     * Flatten Markdown to a single line of plain text — no syntax, no tags,
     * no line breaks. For headings, badges, and other one-line surfaces.
     */
    public static function toPlainText(?string $markdown, ?int $limit = null): string
    {
        $text = html_entity_decode(
            strip_tags(self::toHtml($markdown)),
            ENT_QUOTES | ENT_HTML5,
        );

        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return $limit === null ? $text : Str::limit($text, $limit);
    }
}
