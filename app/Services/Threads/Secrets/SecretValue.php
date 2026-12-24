<?php

namespace App\Services\Threads\Secrets;

/**
 * What Yak accepts as a key.
 */
final class SecretValue
{
    public const int MAX_LENGTH = 16_384;

    /** A shorter value stands in ordinary answers of a website, where the proxy would replace it. */
    private const int MIN_HIDDEN_LENGTH = 8;

    /** A copied key often brings an empty line along. */
    public static function clean(#[\SensitiveParameter] string $value): string
    {
        return str_contains(trim($value), "\n") ? trim($value) . "\n" : trim($value);
    }

    /**
     * Whether a variable can hold a secret. Only names that say otherwise do not, such as AWS_ACCESS_KEY_ID: a
     * DATABASE_URL or a DSN often has a password in it.
     */
    public static function isSecretName(string $variable): bool
    {
        return preg_match('/(?:^|_)(?:ID|HOST|HOSTNAME|SERVER|PORT|USER|USERNAME|LOGIN|EMAIL|REGION|ZONE|DB|DATABASE|NAME|ACCOUNT|ORG|ORGANIZATION|TEAM|PROJECT|ENV|ENVIRONMENT)$/', $variable) !== 1;
    }

    /**
     * The passwords of the logins in addresses, such as mysql://user:password@host. Each counts up to the last @ and up to
     * the first one: a password can hold an @, and another address can follow. A port is no password.
     *
     * @return list<string>
     */
    public static function passwordsInAddresses(#[\SensitiveParameter] string $value): array
    {
        preg_match_all('~://[^/\s:@]*:(?!\d{1,5}[/?\#])(?=(\S+)@)([^\s@]+)@~', $value, $found);

        return array_values(array_unique([...$found[1], ...$found[2]]));
    }

    /** Why the value cannot be used, as a sentence for the person, or null. */
    public static function problem(#[\SensitiveParameter] string $value, bool $isHidden): ?string
    {
        return match (true) {
            trim($value) === '' => 'The key is empty.',
            strlen($value) > self::MAX_LENGTH || str_contains($value, "\0") => 'This does not look like a key: it is too long or not text.',
            $isHidden && preg_match('/^[\x21-\x7e](?:[\x20-\x7e]*[\x21-\x7e])?$/', $value) !== 1 => 'Yak can only hide a key of one line of plain letters, digits and signs.',
            $isHidden && strlen($value) < self::MIN_HIDDEN_LENGTH => 'Yak can only hide a key of at least ' . self::MIN_HIDDEN_LENGTH . ' characters.',
            default => null,
        };
    }
}
