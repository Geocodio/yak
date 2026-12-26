<?php

namespace App\Services\OnePassword;

/**
 * Picks the item that a request most likely means, by its website and the words of its title, and the fields for its
 * variables. The person always sees the item before they approve, so a wrong one costs a click.
 *
 * @phpstan-import-type VaultItem from OnePassword
 * @phpstan-import-type ItemField from OnePassword
 */
final class ItemMatch
{
    /** Words that nearly every key has in its name. */
    private const array COMMON_WORDS = ['api', 'key', 'token', 'secret', 'password', 'login', 'account', 'access', 'the', 'for', 'and', 'a', 'to', 'of'];

    /** Different words for the same thing in the name of a variable and of a field. */
    private const array SAME_WORDS = ['username' => 'user', 'hostname' => 'host', 'server' => 'host', 'db' => 'database', 'pwd' => 'password', 'pass' => 'password'];

    /**
     * @param  list<VaultItem>  $items
     * @param  list<string>  $hosts
     * @return VaultItem|null
     */
    public static function best(array $items, string $label, string $variable, array $hosts): ?array
    {
        $words = self::words($label . ' ' . str_replace('_', ' ', $variable));
        $best = null;
        $bestScore = 0;

        foreach ($items as $item) {
            $score = 2 * count(array_intersect($words, self::words($item['title'])));

            foreach ($hosts as $host) {
                if (array_any($item['hosts'], fn (string $itemHost): bool => self::site($itemHost) === self::site($host))) {
                    $score += 3;

                    break;
                }
            }

            if ($score > $bestScore) {
                [$best, $bestScore] = [$item, $score];
            }
        }

        return $best;
    }

    /**
     * The field for the key and for each variable that comes along, or null when none fits. Claude sees what comes along,
     * so beside a hidden key it is never a field that holds a secret.
     *
     * @param  list<ItemField>  $fields
     * @param  list<string>  $also
     * @return array{fieldId: ?string, also: list<array{variable: string, fieldId: ?string}>}
     */
    public static function fields(array $fields, string $variable, array $also, bool $isHidden): array
    {
        $secret = array_values(array_filter($fields, fn (array $field): bool => $field['isSecret']));
        $fieldId = self::field($secret, $variable) ?? $secret[0]['id'] ?? null;
        $others = array_values(array_filter($fields, fn (array $field): bool => $field['id'] !== $fieldId && ! ($isHidden && $field['isSecret'])));

        return ['fieldId' => $fieldId, 'also' => array_map(fn (string $name): array => ['variable' => $name, 'fieldId' => self::field($others, $name)], $also)];
    }

    /**
     * The field whose name has the most words of the variable, and no other word: AWS_ACCESS_KEY_ID is "access key id",
     * not "secret access key".
     *
     * @param  list<ItemField>  $fields
     */
    private static function field(array $fields, string $variable): ?string
    {
        $wanted = self::plainWords($variable);
        $best = null;
        $bestCount = 0;

        foreach ($fields as $field) {
            $words = self::plainWords($field['label']);

            if (count($words) > $bestCount && array_diff($words, $wanted) === []) {
                [$best, $bestCount] = [$field['id'], count($words)];
            }
        }

        return $best;
    }

    /**
     * @return list<string>
     */
    private static function plainWords(string $text): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), flags: PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_map(fn (string $word): string => self::SAME_WORDS[$word] ?? $word, $words)));
    }

    /**
     * @return list<string>
     */
    private static function words(string $text): array
    {
        return array_values(array_diff(array_unique(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), flags: PREG_SPLIT_NO_EMPTY) ?: []), self::COMMON_WORDS));
    }

    /** The last two labels: enough to see that api.example.com and app.example.com belong together. */
    private static function site(string $host): string
    {
        return implode('.', array_slice(explode('.', $host), -2));
    }
}
