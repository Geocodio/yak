<?php

namespace App\Services\Threads\Secrets;

use InvalidArgumentException;

/**
 * The websites a hidden key may go to: whole host names, no wildcards, addresses or ports. The broker sends the key to
 * exactly these and nowhere else.
 */
final class SecretHosts
{
    public const int MAX = 5;

    private const string PUBLIC_NAME = '/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])$/';

    /**
     * @param  array<array-key, mixed>  $entries  host names, or addresses that start with https://
     * @return list<string>
     *
     * @throws InvalidArgumentException with a sentence for a person
     */
    public static function clean(array $entries): array
    {
        $hosts = [];

        foreach ($entries as $entry) {
            $text = strtolower(trim(is_string($entry) ? $entry : ''));

            if ($text === '') {
                continue;
            }

            $host = str_contains($text, '://') ? (string) parse_url($text, PHP_URL_HOST) : rtrim($text, '/');

            if (str_starts_with($text, 'http://') || preg_match(self::PUBLIC_NAME, $host) !== 1) {
                throw new InvalidArgumentException('"' . mb_substr($text, 0, 80) . '" is not a website name such as api.example.com. The key only goes to public websites over https.');
            }

            $hosts[] = $host;
        }

        $hosts = array_values(array_unique($hosts));

        if (count($hosts) > self::MAX) {
            throw new InvalidArgumentException('Name at most ' . self::MAX . ' websites.');
        }

        return $hosts;
    }
}
