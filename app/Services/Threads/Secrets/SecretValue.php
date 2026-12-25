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
     * DATABASE_URL or a DSN often has a password in it, a VAULT_SECRET_ID is one, and a service account is often a file with a key.
     */
    public static function isSecretName(string $variable): bool
    {
        return preg_match('/(?:SECRET|TOKEN|PASS|PASSWORD|PASSWD|PASSPHRASE|PASSCODE|PWD|CREDENTIAL)S?(?:_|$)|SESSION_?ID$|SERVICE_?ACCOUNT$/', $variable) === 1
            || preg_match('/(?:^|_)(?:ID|HOST|HOSTNAME|SERVER|PORT|USER|USERNAME|LOGIN|EMAIL|ADDRESS|DOMAIN|REGION|ZONE|LOCATION|DB|DATABASE|BUCKET|CLUSTER|NAMESPACE|WORKSPACE|NAME|PROFILE|ACCOUNT|ORG|ORGANIZATION|TEAM|PROJECT|ENV|ENVIRONMENT)$/', $variable) !== 1;
    }

    /** Whether a value can have a login in an address. When in doubt it does: https://example.com/@sam counts too. */
    public static function hasLogin(#[\SensitiveParameter] string $value): bool
    {
        return preg_match('~://\S*@~', $value) === 1;
    }

    /**
     * What to recognise of the logins in addresses: the password of mysql://user:password@host, and a token that stands
     * in place of the user. A password counts up to the last @ and up to the first one after its start: it can hold an @,
     * and another address can follow. A port before a path such as /@sam is no password.
     *
     * @return list<string>
     */
    public static function secretsInAddresses(#[\SensitiveParameter] string $value): array
    {
        // It only looks ahead, so an address never takes the start of the next one along.
        preg_match_all('~://(?=[^/\s:]*:(?!\d{1,5}/(?:\S*/)?@)(?=(\S+)@)(@?[^\s@]+)@)~', $value, $passwords);
        preg_match_all('~://((?=[^/\s:@]*\d)[^/\s:@]{16,})(?::[^\s/]*)?@~', $value, $tokens);

        return array_values(array_unique([...$passwords[1], ...$passwords[2], ...$tokens[1]]));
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
