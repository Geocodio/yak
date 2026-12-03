<?php

namespace App\Support;

/**
 * Makes text written by a model safe to post to GitHub without parsing
 * Markdown: no pings, no HTML, no images, no fences or link definitions that
 * change how Yak's own text renders. Code goes through fenced().
 */
final class ModelText
{
    private const BLOCK_PREFIX = '^((?:[ \t]*(?:>|[-*+]|\d+[.)]))*[ \t]*)';

    /**
     * Line endings become LF, control characters, bidi overrides and
     * zero-width characters go, and the Unicode line separators become LF.
     * Removing the zero-width characters first means the ones Yak inserts
     * afterwards are the only ones left.
     */
    public static function clean(string $text): string
    {
        $text = mb_scrub($text);
        $text = str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}"], "\n", $text);
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);

        return (string) preg_replace('/[\x{202A}-\x{202E}\x{2066}-\x{2069}\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', $text);
    }

    /**
     * Prose: pings, issue references, tags, comments, images, character references, links,
     * link definitions and line-leading fences are all made inert by
     * inserting a zero-width space, never an entity or a backslash, so text
     * inside code spans reads the same.
     */
    public static function prose(string $text): string
    {
        $text = trim(self::clean($text));
        $text = (string) preg_replace('/(?<!&)#(?=\d)/', "#\u{200B}", $text);
        $text = (string) preg_replace('/&(?=(?:#\d+|#[xX][0-9a-fA-F]+|[A-Za-z][A-Za-z0-9]*);)/', "&\u{200B}", $text);
        $text = (string) preg_replace('/(?<![A-Za-z0-9])@(?=[A-Za-z0-9_])/', "@\u{200B}", $text);
        $text = (string) preg_replace('/<(?=[A-Za-z\/!?])/', "<\u{200B}", $text);
        $text = (string) preg_replace('/!(?=\[)/', "!\u{200B}", $text);
        $text = (string) preg_replace('/\](?=[(\[:])/', "]\u{200B}", $text);

        return (string) preg_replace('/' . self::BLOCK_PREFIX . '(?=`{3,}|~{3,})/m', "$1\u{200B}", $text);
    }

    /**
     * A value in an inline code span: no backticks, no line breaks.
     */
    public static function span(string $value): string
    {
        return '`' . trim((string) preg_replace('/\s+/', ' ', str_replace('`', '', self::clean($value)))) . '`';
    }

    /**
     * A name or short phrase in running text, kept to one line of prose.
     */
    public static function plain(string $value): string
    {
        return self::prose((string) preg_replace('/\s+/', ' ', str_replace('`', '', self::clean($value))));
    }

    /**
     * Code in a fence longer than any backtick run inside it, so the text
     * cannot close the fence.
     */
    public static function fenced(string $text, string $info = ''): string
    {
        $text = self::clean($text);
        preg_match_all('/`+/', $text, $runs);
        // No line inside the fence may read as a fence line to GitHub or to ReviewSuggestion.
        $text = (string) preg_replace('/^(?= {0,3}(?:`{3,}|~{3,}))/m', "\u{200B}", $text);

        $fence = str_repeat('`', max(3, max(array_map('strlen', $runs[0] ?: [''])) + 1));
        $info = (string) preg_replace('/[^A-Za-z0-9_+-]/', '', $info);

        return "{$fence}{$info}\n{$text}\n{$fence}";
    }
}
