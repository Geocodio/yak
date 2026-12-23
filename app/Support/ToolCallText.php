<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * A tool call in words a person reads: the tool's name and every input field by name.
 */
final class ToolCallText
{
    private const array ACRONYMS = ['Api' => 'API', 'Html' => 'HTML', 'Id' => 'ID', 'Ids' => 'IDs', 'Json' => 'JSON', 'Sql' => 'SQL', 'Url' => 'URL', 'Urls' => 'URLs'];

    /** The longest nested value, in characters, that stays on one line. */
    private const int ONE_LINE = 60;

    /**
     * `mcp__linear__save_comment` as "Linear: save comment", one of Yak's own tools without the service; the name of a
     * built-in tool stays.
     */
    public static function name(string $toolName): string
    {
        if (preg_match('/^mcp__(.+?)__(.+)$/s', $toolName, $parts) !== 1) {
            return $toolName;
        }

        $action = str_replace('_', ' ', $parts[2]);

        return Str::ucfirst($parts[1] === 'yak' ? $action : str_replace('_', ' ', $parts[1]) . ': ' . $action);
    }

    /**
     * Every field, none left out: a person approves exactly this. Nested data stays code.
     *
     * @param  array<array-key, mixed>  $input
     * @return list<array{label: string, value: string, isCode: bool}>
     */
    public static function inputs(array $input): array
    {
        return array_map(fn (int|string $key, mixed $value): array => ['label' => self::label((string) $key), 'value' => self::value($value), 'isCode' => is_array($value)], array_keys($input), $input);
    }

    private static function label(string $key): string
    {
        $words = explode(' ', strtolower((string) preg_replace(['/(?<=[a-z0-9])(?=[A-Z])/', '/[_-]+/'], ' ', $key)));
        $words = array_map(fn (string $word): string => self::ACRONYMS[ucfirst($word)] ?? $word, $words);

        return Str::ucfirst(implode(' ', $words));
    }

    private static function value(mixed $value): string
    {
        if (is_array($value)) {
            $line = (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            return mb_strlen($line) <= self::ONE_LINE ? $line : (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return match ($value) {
            true => 'Yes',
            false => 'No',
            null => 'None',
            '' => 'Empty',
            default => is_string($value) ? $value : (string) json_encode($value),
        };
    }
}
