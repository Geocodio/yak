<?php

namespace App\Services\OnePassword;

/**
 * Picks the item that a request most likely means, by its website and the words of its title. The person always sees
 * the pick before they approve, so a wrong one costs a click.
 *
 * @phpstan-import-type VaultItem from OnePassword
 */
final class ItemMatch
{
    /** Words that nearly every key has in its name. */
    private const array COMMON_WORDS = ['api', 'key', 'token', 'secret', 'password', 'login', 'account', 'access', 'the', 'for', 'and', 'a', 'to', 'of'];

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
