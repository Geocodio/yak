<?php

namespace App\Support;

/**
 * Lines Yak and its tools add to a reply for themselves: the visual capture verdict, the
 * "Generated with" credit, a co-author trailer and the session link. People never read them.
 */
final class ReplyTrailers
{
    private const LINE = '/^[\s>*_#-]*(?:\p{So}\s*)?(?:Visual capture:|Generated with\b|Co-Authored-By:|Claude-Session:|https:\/\/claude\.ai\/code\/session_\S*\s*$)/iu';

    private const STARTS = ['visual capture:', 'generated with', 'co-authored-by:', 'claude-session:', 'https://claude.ai/code/session_'];

    public static function strip(string $text): string
    {
        if (! self::holds($text)) {
            return $text;
        }

        $lines = array_filter(
            preg_split('/\R/u', $text) ?: [],
            fn (string $line): bool => preg_match(self::LINE, $line) !== 1,
        );

        return trim((string) preg_replace('/\n{3,}/', "\n\n", implode("\n", $lines)));
    }

    /**
     * Whether one complete line is such a line.
     */
    public static function isInternalLine(string $line): bool
    {
        return preg_match(self::LINE, $line) === 1;
    }

    /**
     * Whether a line that is still arriving can turn into such a line, so a stream holds it back until the line ends.
     */
    public static function couldBecomeInternalLine(string $partial): bool
    {
        $start = strtolower(ltrim((string) preg_replace('/^[\s>*_#-]*(?:\p{So}\s*)?/u', '', $partial)));

        if ($start === '') {
            return true;
        }

        foreach (self::STARTS as $marker) {
            if (str_starts_with($marker, $start) || str_starts_with($start, $marker)) {
                return true;
            }
        }

        return false;
    }

    public static function holds(string $text): bool
    {
        return preg_match(self::LINE . 'm', $text) === 1;
    }
}
