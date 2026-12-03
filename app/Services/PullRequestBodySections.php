<?php

namespace App\Services;

use App\Support\MarkdownText;

/**
 * Yak owns a few HTML-comment-delimited blocks inside a pull request body.
 * Each block is replaced wholesale by whichever job owns it, and nothing
 * outside the markers is ever touched, so a human can edit the rest of
 * the body freely.
 */
final class PullRequestBodySections
{
    public const string DESCRIPTION = 'description';

    public const string SCREENSHOTS = 'screenshots';

    public const string WALKTHROUGH = 'walkthrough';

    public const string SIBLINGS = 'siblings';

    public const string HEADER = 'header';

    public const string RISK = 'risk';

    public const string NOTES = 'notes';

    public const string CHANGES = 'changes';

    public const string CLOSING = 'closing';

    public static function startMarker(string $name): string
    {
        return "<!-- yak:{$name} -->";
    }

    public static function endMarker(string $name): string
    {
        return "<!-- /yak:{$name} -->";
    }

    /** Markers inside the content are escaped, so no text a block carries can open or close a block. */
    public static function wrap(string $name, string $content): string
    {
        return self::startMarker($name) . "\n" . MarkdownText::withoutYakMarkers($content) . "\n" . self::endMarker($name);
    }

    public static function has(string $body, string $name): bool
    {
        return str_contains($body, self::startMarker($name)) && str_contains($body, self::endMarker($name));
    }

    /**
     * `$section` is the already-wrapped block. Returns the body unchanged
     * when the markers are absent; callers decide whether to append.
     */
    public static function replace(string $body, string $name, string $section): string
    {
        if (! self::has($body, $name)) {
            return $body;
        }

        $pattern = '/' . preg_quote(self::startMarker($name), '/') . '.*?' . preg_quote(self::endMarker($name), '/') . '/s';

        // preg_replace_callback (not preg_replace) so a literal '$1' or a
        // trailing backslash in the section is never read as a backreference.
        return preg_replace_callback($pattern, fn (): string => $section, $body, 1) ?? $body;
    }

    /**
     * A body written with the media layout has both the header and the walkthrough blocks. Only such a body
     * gets the media rows; a body of an older shape keeps the blocks it has.
     */
    public static function hasMediaLayout(string $body): bool
    {
        return self::has($body, self::HEADER) && self::has($body, self::WALKTHROUGH);
    }

    /**
     * Like `replace`, but a screenshots block the media layout lacks is inserted right after the walkthrough
     * block, where the builder puts it.
     */
    public static function replaceMediaBlock(string $body, string $name, string $section): string
    {
        if ($name !== self::SCREENSHOTS || self::has($body, $name) || ! self::hasMediaLayout($body)) {
            return self::replace($body, $name, $section);
        }

        $anchor = self::endMarker(self::WALKTHROUGH);
        $insertAt = (int) strpos($body, $anchor) + strlen($anchor);

        return substr($body, 0, $insertAt) . "\n\n{$section}" . substr($body, $insertAt);
    }
}
