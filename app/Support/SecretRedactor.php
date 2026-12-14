<?php

namespace App\Support;

final class SecretRedactor
{
    public const REPLACEMENT = '[redacted]';

    private const PATTERNS = [
        '/sk-ant-[A-Za-z0-9_-]{8,}/',
        '/yakph-[A-Za-z0-9_-]{20,}/',
        '/Bearer\s+[A-Za-z0-9._~+\/-]{20,}=*/',
        '/\bgh[pousr]_[A-Za-z0-9]{20,}/',
        '/\bgithub_pat_[A-Za-z0-9_]{20,}/',
        '/(?<=:\/\/)[^\s\/@]+(?=@)/',
    ];

    public static function redact(string $text): string
    {
        return preg_replace(self::PATTERNS, self::REPLACEMENT, $text) ?? $text;
    }

    /**
     * @param  array<array-key, mixed>  $secrets
     */
    public static function redactExact(string $text, array $secrets): string
    {
        $values = array_filter(array_map('strval', $secrets), fn (string $value): bool => strlen($value) >= 4);
        usort($values, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return self::redact(str_replace($values, self::REPLACEMENT, $text));
    }

    /**
     * Replaces a secret in the forms a server repeats it in, then runs the general patterns. A
     * secret of fewer than 4 characters is left alone, like every value of redactExact.
     */
    public static function redactSecret(string $text, #[\SensitiveParameter] string $secret): string
    {
        return self::redactExact($text, self::forms($secret));
    }

    /**
     * The secret as typed, rawurlencoded, urlencoded, with lowercase percent hex, and JSON escaped
     * with and without escaped slashes, unicode and JSON_HEX_* escapes, in either hex case, and HTML escaped. Empty for a secret of fewer than 4 characters.
     *
     * @return list<string>
     */
    public static function forms(#[\SensitiveParameter] string $secret): array
    {
        if (strlen($secret) < 4) {
            return [];
        }

        $forms = [$secret, rawurlencode($secret), urlencode($secret)];

        $forms[] = htmlspecialchars($secret, ENT_QUOTES | ENT_SUBSTITUTE);
        $hex = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

        foreach ([0, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE] as $flags) {
            foreach ([0, $hex] as $hexFlags) {
                $json = substr((string) json_encode($secret, $flags | $hexFlags | JSON_INVALID_UTF8_SUBSTITUTE), 1, -1);
                $forms[] = $json;
                $forms[] = (string) preg_replace_callback('/\\\\u[0-9a-fA-F]{4}/', fn (array $match): string => '\\u' . strtoupper(substr($match[0], 2)), $json);
                $forms[] = (string) preg_replace_callback('/\\\\u[0-9a-fA-F]{4}/', fn (array $match): string => '\\u' . strtolower(substr($match[0], 2)), $json);
            }
        }

        foreach ([$forms[1], $forms[2]] as $encoded) {
            $forms[] = (string) preg_replace_callback('/%[0-9A-F]{2}/', fn (array $match): string => strtolower($match[0]), $encoded);
        }

        return array_values(array_unique($forms));
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function redactArray(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($value)) {
                $data[$key] = self::redact($value);
            } elseif (is_array($value)) {
                $data[$key] = self::redactArray($value);
            }
        }

        return $data;
    }
}
