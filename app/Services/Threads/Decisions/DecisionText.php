<?php

namespace App\Services\Threads\Decisions;

use Illuminate\Support\Str;

/**
 * The words of a decision: the title of its card and the names of its variant files.
 */
final class DecisionText
{
    /**
     * `Jonas's request would undo Priya's`, from the two full names.
     */
    public static function clashTitle(string $secondName, string $firstName): string
    {
        return self::firstName($secondName) . "'s request would undo " . self::firstName($firstName) . "'s";
    }

    public static function firstName(string $name): string
    {
        return Str::before(trim($name), ' ');
    }

    /**
     * `board.html` and `a` give `board.variant-a.html`: the variant sits next to the file, with its extension.
     */
    public static function variantName(string $fileName, string $variant): string
    {
        $extension = pathinfo($fileName, PATHINFO_EXTENSION);
        $stem = $extension === '' ? $fileName : substr($fileName, 0, -(strlen($extension) + 1));

        return "{$stem}.variant-{$variant}" . ($extension === '' ? '' : ".{$extension}");
    }

    /**
     * The first line of a request, as the card shows it.
     */
    public static function firstLine(string $text, int $limit = 160): string
    {
        return mb_substr(trim((string) strtok($text, "\n")), 0, $limit);
    }
}
