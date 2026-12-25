<?php

namespace App\Support;

/**
 * Turns captured terminal output into plain text for places that do not draw colors.
 */
class TerminalText
{
    /** CSI sequences such as colors (also one that is cut off at the end), OSC titles, character set switches and two-byte escapes. */
    private const string ESCAPE_PATTERN = '~\e\[[0-?]*[ -/]*(?:[@-\~]|$)|\e\][^\x07\e]*(?:\x07|\e\\\\)|\e[()][A-Z0-9]|\e[@-_]~';

    public static function plain(string $text): string
    {
        return (string) preg_replace(self::ESCAPE_PATTERN, '', $text);
    }
}
