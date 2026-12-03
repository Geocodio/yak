<?php

namespace App\Support;

/**
 * Makes untrusted text safe to place inside a single line of GitHub-flavoured
 * Markdown, such as a table cell or list item.
 */
class MarkdownText
{
    /** Whitespace runs become one space, Markdown and HTML metacharacters are backslash-escaped. */
    public static function inline(string $text, int $max = 200): string
    {
        $escaped = (string) preg_replace('/[\\\\`*_{}\[\]<>()#+\-!|~]/', '\\\\$0', self::flatten($text, $max));

        return str_replace('@', "@\u{200B}", $escaped);
    }

    /** A code span that cannot be closed early: backticks never appear inside it, and table pipes stay escaped. */
    public static function code(string $text, int $max = 200): string
    {
        return '`' . str_replace(['`', '|'], ["'", '\\|'], self::flatten($text, $max)) . '`';
    }

    /**
     * Escapes the start of every comment shaped like one of Yak's section markers (`<!-- yak:` or `<!-- /yak:`).
     * Nothing is deleted, so no two harmless halves can join into a marker, and ordinary comments stay. Applies
     * inside code too, because Yak finds its markers with a plain string search.
     */
    public static function withoutYakMarkers(string $text): string
    {
        $pattern = '/<!--(?=\s*\/?\s*yak:)/i';

        while (preg_match($pattern, $text) === 1) {
            $text = (string) preg_replace($pattern, '&lt;!--', $text);
        }

        return $text;
    }

    /**
     * A token that any live GitHub construct needs, matched anywhere without deciding what is code:
     * mentions and email links need `@`; issue references need `#` plus a digit, `GH-` plus a digit, or a
     * path such as `owner/repo/issues/1`; links and images need a scheme, `www.`, `mailto:`, `github.com`,
     * link syntax (`![`, or `]` before `(`, `:` or `[`) or `<`; HTML, comments and Yak's markers need `<`;
     * character references need `&` before `#` or a letter.
     */
    private const string LIVE_TOKEN_PATTERN = '~@|#\d|gh-\d|<|&[#a-z]|://|www\.|mailto:|github\.com|!\[|\]\s*[(:\[]|(?:issues|pulls?|discussions)/\d~i';

    /** True when the text holds no token a live mention, reference, link, image, HTML or character reference needs. */
    public static function isInert(string $text): bool
    {
        return preg_match(self::LIVE_TOKEN_PATTERN, $text) === 0;
    }

    /** Whitespace runs become one space, the text is trimmed and cut at `$max` characters; no escaping. */
    public static function flatten(string $text, int $max): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($text) > $max ? mb_substr($text, 0, $max) . '…' : $text;
    }
}
