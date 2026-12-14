<?php

namespace App\Services\Datasets;

use LogicException;
use RuntimeException;
use SensitiveParameter;

/**
 * The login values one dataset's config asks for, taken from this server's
 * environment (`YAK_DATASET_SECRET_<NAME>`). A name the config does not list is
 * never reachable, whatever else the server holds.
 *
 * The values leave this object only through `environment()` and
 * `environmentFile()`; neither the debug output nor serialization shows them.
 */
final class DatasetSecrets
{
    /**
     * @param  array<string, string>  $values  non-empty values by login name
     * @param  list<string>  $names  the logins the config asks for
     */
    private function __construct(
        private readonly array $names,
        #[SensitiveParameter] private readonly array $values,
        private readonly ?DatasetSource $source,
    ) {}

    public static function for(DatasetConfig $config): self
    {
        if (! $config->isCommand()) {
            return new self([], [], DatasetSource::fromConfig());
        }

        $configured = (array) config('yak.datasets.secrets', []);
        $values = [];

        foreach ($config->secrets as $name) {
            $value = $configured[$name] ?? '';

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
     * @return array<string, string>
     */
    public function environment(): array
    {
        return $this->source?->awsEnvironment() ?? $this->values;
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
            $lines[] = $this->line($name, $value, 'variable');
        }

        foreach ($this->values as $name => $value) {
            $lines[] = $this->line($name, $value, 'login');
        }

        return $lines === [] ? '' : implode("\n", $lines) . "\n";
    }

    /**
     * Replaces every login value, in the forms it takes inside URLs and JSON,
     * and the user part of any URL.
     */
    public function redact(string $text): string
    {
        $forms = [];

        foreach ([...array_values($this->environment())] as $value) {
            if ($value === '') {
                continue;
            }

            $forms[] = [$value, strlen($value) < 4];

            if (strlen($value) >= 4) {
                foreach ([rawurlencode($value), urlencode($value), ...$this->jsonForms($value)] as $form) {
                    $forms[] = [$form, false];
                }
            }
        }

        usort($forms, fn (array $left, array $right): int => strlen($right[0]) <=> strlen($left[0]));

        foreach ($forms as [$form, $isWholeWord]) {
            $text = $isWholeWord
                ? (string) preg_replace('/(?<![A-Za-z0-9_])' . preg_quote($form, '/') . '(?![A-Za-z0-9_])/', '[redacted]', $text)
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
     * @return list<string>
     */
    private function jsonForms(string $value): array
    {
        $forms = [];

        foreach ([JSON_INVALID_UTF8_SUBSTITUTE, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE] as $flags) {
            $encoded = json_encode($value, $flags);

            if ($encoded !== false) {
                $forms[] = substr($encoded, 1, -1);
            }
        }

        return $forms;
    }

    private function line(string $name, string $value, string $kind): string
    {
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $name) !== 1) {
            throw new RuntimeException("The {$kind} name {$name} is not a valid environment variable name.");
        }

        if (preg_match('/[\r\n]/', $value) === 1) {
            throw new RuntimeException("The {$kind} {$name} contains a line break.");
        }

        if (str_contains($value, "\0")) {
            throw new RuntimeException("The {$kind} {$name} contains a NUL byte.");
        }

        return $name . '="' . preg_replace('/["\\\\`$]/', '\\\\$0', $value) . '"';
    }
}
