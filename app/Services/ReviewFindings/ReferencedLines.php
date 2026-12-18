<?php

namespace App\Services\ReviewFindings;

/**
 * A hash of the lines a finding points at, so a "don't fix" answer holds until those lines change. Whitespace at the
 * ends of a line and line endings do not count as a change.
 */
final class ReferencedLines
{
    public static function hash(string $fileContent, int $startLine, ?int $endLine = null): string
    {
        $lines = preg_split('/\R/', $fileContent) ?: [];
        $first = max(1, $startLine);
        $last = max($first, $endLine ?? $first);
        $slice = array_map(rtrim(...), array_slice($lines, $first - 1, $last - $first + 1));

        return hash('sha256', implode("\n", $slice));
    }
}
