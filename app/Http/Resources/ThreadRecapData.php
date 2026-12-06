<?php

namespace App\Http\Resources;

use App\Support\SecretRedactor;
use Illuminate\Support\Str;

/**
 * What happened in a shared thread since a person last looked, built from stored records only.
 */
class ThreadRecapData
{
    public const MAX_ITEMS = 8;

    public const CLOSING_LINE_LIMIT = 160;

    public const EXCERPT_LIMIT = 120;

    /**
     * The last plain line of Claude's final result text, without code, markdown or secrets.
     */
    public static function closingLine(?string $resultText): ?string
    {
        if ($resultText === null || trim($resultText) === '') {
            return null;
        }

        $text = SecretRedactor::redact($resultText);
        $text = preg_replace('/^```.*?^```[^\n]*$/ms', '', $text) ?? $text;

        $lines = array_filter(
            array_map('trim', explode("\n", $text)),
            fn (string $line): bool => $line !== '' && ! str_starts_with($line, '[Yak:') && ! str_starts_with($line, '```'),
        );

        if ($lines === []) {
            return null;
        }

        $line = (string) end($lines);
        $line = preg_replace('/^(?:(?:#+|>|[-*+]|\d+\.)\s*)+/', '', $line) ?? $line;
        $line = str_replace(['**', '__', '`'], '', $line);
        $line = trim(preg_replace('/\s+/', ' ', $line) ?? $line);

        return $line === '' ? null : Str::limit($line, self::CLOSING_LINE_LIMIT, '…');
    }
}
