<?php

namespace App\Services\Datasets;

use LogicException;
use RuntimeException;
use SensitiveParameter;

/**
 * The login values one dataset's config asks for, taken from this server's
 * environment (`YAK_DATASET_SECRET_<NAME>`, read from getenv() and $_ENV, never
 * from config, so a cached config file cannot hold them). A name the config does
 * not list is never reachable, whatever else the server holds.
 *
 * The values leave this object only through `environment()` and
 * `environmentFile()`; neither the debug output nor serialization shows them.
 * Constructing it never throws, so `missing()` and `redact()` work for any value.
 */
final class DatasetSecrets
{
    private const VARIABLE_PREFIX = 'YAK_DATASET_SECRET_';

    /**
     * @param  list<string>  $names  the logins the config asks for
     * @param  array<string, string>  $values  non-empty values by name
     */
    private function __construct(
        private readonly array $names,
        #[SensitiveParameter] private readonly array $values,
        private readonly ?DatasetSource $source,
    ) {}

    public static function for(DatasetConfig $config): self
    {
        if (! $config->isCommand()) {
            $source = DatasetSource::fromConfig();

            return new self([], $source->awsEnvironment(), $source);
        }

        $values = [];

        foreach ($config->secrets as $name) {
            $value = getenv(self::VARIABLE_PREFIX . $name);
            $value = is_string($value) ? $value : ($_ENV[self::VARIABLE_PREFIX . $name] ?? '');

            if (is_string($value) && $value !== '') {
                $values[$name] = $value;
            }
        }

        return new self($config->secrets, $values, null);
    }

    /**
     * What an operator has to set: login names (command form) or S3 settings.
     *
     * @return list<string>
     */
    public function missing(): array
    {
        if ($this->source !== null) {
            return $this->source->missingSettings();
        }

        return array_values(array_filter($this->names, fn (string $name): bool => ! isset($this->values[$name])));
    }

    /**
     * The values for the data sandbox: the named logins (command form) or the
     * two AWS variables (S3 form). Refuses a value a file line cannot hold.
     *
     * @return array<string, string>
     */
    public function environment(): array
    {
        foreach ($this->values as $name => $value) {
            $this->assertOneLine($name, $value, 'login');
        }

        return $this->values;
    }

    /**
     * A systemd EnvironmentFile: each value in double quotes, with a backslash
     * before the four characters (`"`, `\`, `` ` ``, `$`) that systemd removes
     * it from again. Every other character, `%` included, stays literal.
     *
     * @param  array<string, string>  $plain  non-secret variables written ahead of the logins
     */
    public function environmentFile(array $plain): string
    {
        $lines = [];

        foreach ($plain as $name => $value) {
            $this->assertOneLine($name, $value, 'variable');
            $lines[] = $this->line($name, $value);
        }

        foreach ($this->environment() as $name => $value) {
            $lines[] = $this->line($name, $value);
        }

        return $lines === [] ? '' : implode("\n", $lines) . "\n";
    }

    /**
     * Replaces every login value, in the forms it takes inside URLs and JSON,
     * and the user part of any URL. Base64 forms are not covered.
     */
    public function redact(string $text): string
    {
        $forms = [];

        foreach ($this->values as $value) {
            $forms[] = [$value, strlen($value) < 4];

            if (strlen($value) >= 4) {
                foreach ($this->encodedForms($value) as $form) {
                    $forms[] = [$form, false];
                }
            }
        }

        usort($forms, fn (#[SensitiveParameter] array $left, #[SensitiveParameter] array $right): int => strlen($right[0]) <=> strlen($left[0]));

        foreach ($forms as [$form, $isShort]) {
            // A short value of letters or digits is hidden as a whole word only; one of symbols anywhere.
            $text = $isShort && preg_match('/\w/', $form) === 1
                ? (string) preg_replace('/(?<!\w)' . preg_quote($form, '/') . '(?!\w)/', '[redacted]', $text)
                : str_replace($form, '[redacted]', $text);
        }

        return (string) preg_replace('~://[^/\s@]*@~', '://[redacted]@', $text);
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['names' => $this->names, 'missing' => $this->missing()];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('Login values are never serialized.');
    }

    /**
     * Percent-encoded (both cases of the hex digits) and JSON-escaped forms.
     *
     * @return list<string>
     */
    private function encodedForms(#[SensitiveParameter] string $value): array
    {
        $forms = [];

        foreach ([rawurlencode($value), urlencode($value)] as $encoded) {
            $forms[] = $encoded;
            $forms[] = (string) preg_replace_callback('/%[0-9A-F]{2}/', fn (array $match): string => strtolower($match[0]), $encoded);
        }

        foreach ([0, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE] as $flags) {
            $encoded = json_encode($value, $flags | JSON_INVALID_UTF8_SUBSTITUTE);

            if ($encoded !== false) {
                $forms[] = substr($encoded, 1, -1);
            }
        }

        return array_values(array_unique($forms));
    }

    private function assertOneLine(string $name, #[SensitiveParameter] string $value, string $kind): void
    {
        if (preg_match('/[\r\n]/', $value) === 1) {
            throw new RuntimeException("The {$kind} {$name} contains a line break.");
        }

        if (str_contains($value, "\0")) {
            throw new RuntimeException("The {$kind} {$name} contains a NUL byte.");
        }
    }

    private function line(string $name, #[SensitiveParameter] string $value): string
    {
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $name) !== 1) {
            throw new RuntimeException("The variable name {$name} is not a valid environment variable name.");
        }

        return $name . '="' . preg_replace('/["\\\\`$]/', '\\\\$0', $value) . '"';
    }
}
