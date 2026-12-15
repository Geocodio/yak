<?php

namespace App\DataTransferObjects;

use App\Exceptions\ApiRequestRefused;

/**
 * A request for the API client after the trust boundary. It comes from a
 * browser form or from Claude's tool call and is only built when every rule
 * holds. The URL always points at the loopback address and the app's port, and
 * the sender uses `--path-as-is`, so dot segments in the path are sent as typed.
 */
final readonly class ApiRequestInput
{
    private const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    private const FORBIDDEN_HEADERS = ['host', 'content-length', 'transfer-encoding', 'connection'];

    private const MAXIMUM_ROWS = 50;

    private const MAXIMUM_NAME_CHARACTERS = 200;

    private const MAXIMUM_VALUE_BYTES = 8192;

    private const MAXIMUM_BODY_BYTES = 1048576;

    private const MAXIMUM_PATH_CHARACTERS = 2048;

    private const MAXIMUM_URL_BYTES = 65536;

    private const MAXIMUM_KEY_LABEL_CHARACTERS = 100;

    private const PLACEHOLDER = '/\{([A-Za-z0-9_.-]+)\}/';

    /**
     * @param  list<array{name: string, value: string, isOn: bool}>  $parameters
     * @param  list<array{name: string, value: string, isOn: bool}>  $headers
     */
    private function __construct(
        public string $method,
        public string $path,
        public array $parameters,
        public array $headers,
        public string $body,
        public ?string $keyLabel,
    ) {}

    /**
     * @param  array<array-key, mixed>  $data
     *
     * @throws ApiRequestRefused
     */
    public static function fromArray(array $data): self
    {
        $method = is_string($data['method'] ?? null) ? strtoupper($data['method']) : '';

        if (! in_array($method, self::METHODS, true)) {
            throw new ApiRequestRefused('The method must be GET, POST, PUT, PATCH or DELETE.');
        }

        [$path, $queryParameters] = self::splitPath($data['path'] ?? null);

        $parameters = [...$queryParameters, ...self::rows($data['parameters'] ?? [], 'parameter', count($queryParameters))];
        $headers = self::rows($data['headers'] ?? [], 'header');

        if (count($parameters) > self::MAXIMUM_ROWS) {
            throw new ApiRequestRefused('Use at most ' . self::MAXIMUM_ROWS . ' parameters.');
        }

        if (count($headers) > self::MAXIMUM_ROWS) {
            throw new ApiRequestRefused('Use at most ' . self::MAXIMUM_ROWS . ' headers.');
        }

        $body = self::text($data['body'] ?? '', 'The body');

        if (strlen($body) > self::MAXIMUM_BODY_BYTES) {
            throw new ApiRequestRefused('The body can be at most 1 MB.');
        }

        $keyLabel = $data['keyLabel'] ?? null;

        if ($keyLabel !== null) {
            $keyLabel = self::text($keyLabel, 'The key label');

            if (mb_strlen($keyLabel) > self::MAXIMUM_KEY_LABEL_CHARACTERS) {
                throw new ApiRequestRefused('The key label can be at most ' . self::MAXIMUM_KEY_LABEL_CHARACTERS . ' characters.');
            }
        }

        $input = new self($method, $path, $parameters, $headers, $body, $keyLabel === '' ? null : $keyLabel);

        $input->assertPlaceholdersFilled();

        if (strlen($input->url(65535)) > self::MAXIMUM_URL_BYTES) {
            throw new ApiRequestRefused('The whole URL can be at most 64 KB.');
        }

        return $input;
    }

    /** @return array{method: string, path: string, parameters: list<array{name: string, value: string, isOn: bool}>, headers: list<array{name: string, value: string, isOn: bool}>, body: string, keyLabel: ?string} */
    public function toArray(): array
    {
        return [
            'method' => $this->method,
            'path' => $this->path,
            'parameters' => $this->parameters,
            'headers' => $this->headers,
            'body' => $this->body,
            'keyLabel' => $this->keyLabel,
        ];
    }

    /**
     * The address the sender calls. Placeholders in the path take the value of
     * the parameter with that name; the other parameters that are on make the
     * query, in order, with the test key parameter last.
     *
     * @param  array{name: string, value: string}|null  $keyParameter
     */
    public function url(int $port, #[\SensitiveParameter] ?array $keyParameter = null): string
    {
        $values = $this->placeholderValues();

        $path = (string) preg_replace_callback(
            self::PLACEHOLDER,
            fn (array $match): string => rawurlencode($values[$match[1]] ?? ''),
            $this->path,
        );

        $pairs = [];

        foreach ($this->parameters as $parameter) {
            if ($parameter['isOn'] && ! array_key_exists($parameter['name'], $values)) {
                $pairs[] = rawurlencode($parameter['name']) . '=' . rawurlencode($parameter['value']);
            }
        }

        if ($keyParameter !== null) {
            $pairs[] = rawurlencode($keyParameter['name']) . '=' . rawurlencode($keyParameter['value']);
        }

        return 'http://127.0.0.1:' . $port . $path . ($pairs === [] ? '' : '?' . implode('&', $pairs));
    }

    public function isChanging(): bool
    {
        return $this->method !== 'GET';
    }

    /**
     * Placeholder name => value of the first parameter that is on and has that name.
     *
     * @return array<string, string>
     */
    private function placeholderValues(): array
    {
        preg_match_all(self::PLACEHOLDER, $this->path, $matches);

        $values = [];

        foreach (array_unique($matches[1]) as $name) {
            $values[(string) $name] = '';

            foreach ($this->parameters as $parameter) {
                if ($parameter['isOn'] && $parameter['name'] === $name) {
                    $values[(string) $name] = $parameter['value'];

                    break;
                }
            }
        }

        return $values;
    }

    private function assertPlaceholdersFilled(): void
    {
        foreach ($this->placeholderValues() as $name => $value) {
            if ($value === '') {
                throw new ApiRequestRefused("Fill in {$name}.");
            }
        }
    }

    /**
     * @return array{0: string, 1: list<array{name: string, value: string, isOn: bool}>}
     */
    private static function splitPath(mixed $raw): array
    {
        $raw = self::text($raw, 'The path');

        if (strlen($raw) > self::MAXIMUM_URL_BYTES) {
            throw new ApiRequestRefused('The path can be at most 64 KB.');
        }

        if (preg_match('/[\x00-\x1f\x7f]/', $raw) === 1) {
            throw new ApiRequestRefused('The path cannot hold control characters or line breaks.');
        }

        if (preg_match('/[#\\\\]/', $raw) === 1) {
            throw new ApiRequestRefused('The path cannot hold # or a backslash.');
        }

        if (preg_match('#\A/(?!/)#D', $raw) !== 1) {
            throw new ApiRequestRefused('The path must start with one / and cannot hold a host or a scheme.');
        }

        $query = null;

        if (str_contains($raw, '?')) {
            [$raw, $query] = explode('?', $raw, 2);
        }

        $path = self::encodePath($raw);

        if (mb_strlen($path) > self::MAXIMUM_PATH_CHARACTERS) {
            throw new ApiRequestRefused('The path can be at most 2,048 characters.');
        }

        $parameters = [];

        foreach ($query === null ? [] : explode('&', $query) as $piece) {
            if ($piece === '') {
                continue;
            }

            [$name, $value] = array_pad(explode('=', $piece, 2), 2, '');

            if (urldecode($name) === '') {
                continue;
            }

            $parameters[] = self::row(
                ['name' => urldecode($name), 'value' => urldecode($value), 'isOn' => true],
                'parameter',
                count($parameters) + 1,
            );
        }

        return [$path, $parameters];
    }

    /** Encodes what a URL path cannot hold and keeps existing percent signs and placeholders. */
    private static function encodePath(string $path): string
    {
        $parts = preg_split('/(\{[A-Za-z0-9_.-]+\})/', $path, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);

        if ($parts === false) {
            throw new ApiRequestRefused('The path could not be read.');
        }

        $encoded = '';

        foreach ($parts as $part) {
            $isPlaceholder = preg_match('/\A\{[A-Za-z0-9_.-]+\}\z/D', $part) === 1;

            $encodedPart = $isPlaceholder ? $part : preg_replace_callback(
                '/[^A-Za-z0-9\-._~!$&\'()*+,;=:@\/%]/',
                fn (array $match): string => rawurlencode($match[0]),
                $part,
            );

            if ($encodedPart === null) {
                throw new ApiRequestRefused('The path could not be read.');
            }

            $encoded .= $encodedPart;
        }

        return $encoded;
    }

    /**
     * @return list<array{name: string, value: string, isOn: bool}>
     */
    private static function rows(mixed $rows, string $kind, int $offset = 0): array
    {
        if (! is_array($rows)) {
            throw new ApiRequestRefused("The {$kind}s must be a list.");
        }

        if (count($rows) > self::MAXIMUM_ROWS) {
            throw new ApiRequestRefused('Use at most ' . self::MAXIMUM_ROWS . " {$kind}s.");
        }

        $result = [];

        foreach (array_values($rows) as $index => $row) {
            $result[] = self::row($row, $kind, $offset + $index + 1);
        }

        return $result;
    }

    /**
     * @return array{name: string, value: string, isOn: bool}
     */
    private static function row(mixed $row, string $kind, int $number): array
    {
        $label = ucfirst($kind) . " {$number}";

        if (! is_array($row)) {
            throw new ApiRequestRefused("{$label} must have a name and a value.");
        }

        $isOn = filter_var($row['isOn'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        if ($isOn === null) {
            throw new ApiRequestRefused("{$label}: isOn must be true or false.");
        }

        $name = self::text($row['name'] ?? null, "{$label} name");
        $value = self::text($row['value'] ?? '', "{$label} value");

        if (mb_strlen($name) > self::MAXIMUM_NAME_CHARACTERS) {
            throw new ApiRequestRefused("{$label} name can be at most " . self::MAXIMUM_NAME_CHARACTERS . ' characters.');
        }

        if (strlen($value) > self::MAXIMUM_VALUE_BYTES) {
            throw new ApiRequestRefused("{$label} value can be at most 8 KB.");
        }

        if ($kind === 'header') {
            if (preg_match('/[\x00-\x1f\x7f]/', $name) === 1) {
                throw new ApiRequestRefused("{$label} name cannot hold control characters.");
            }

            if (preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $value) === 1) {
                throw new ApiRequestRefused("{$label} value cannot hold line breaks, null bytes or other control characters.");
            }
        }

        if ($isOn) {
            if ($name === '') {
                throw new ApiRequestRefused("{$label} needs a name.");
            }

            if ($kind === 'header') {
                self::assertSendableHeader($label, $name);
            }
        }

        return ['name' => $name, 'value' => $value, 'isOn' => $isOn];
    }

    private static function assertSendableHeader(string $label, string $name): void
    {
        if (preg_match('/\A[!#$%&\'*+.^_`|~0-9A-Za-z-]+\z/D', $name) !== 1) {
            throw new ApiRequestRefused("{$label} name can only hold letters, digits and these characters: ! # $ % & ' * + - . ^ _ ` | ~");
        }

        if (in_array(strtolower($name), self::FORBIDDEN_HEADERS, true)) {
            throw new ApiRequestRefused("The {$name} header is set by Yak and cannot be used.");
        }
    }

    /** Text as it was typed. A number or a boolean is cast; anything else is refused. */
    private static function text(mixed $value, string $label): string
    {
        $text = match (true) {
            is_string($value) => $value,
            is_int($value), is_float($value) => (string) $value,
            is_bool($value) => $value ? 'true' : 'false',
            default => throw new ApiRequestRefused("{$label} must be text."),
        };

        if (! mb_check_encoding($text, 'UTF-8')) {
            throw new ApiRequestRefused("{$label} is not valid UTF-8 text.");
        }

        return $text;
    }
}
