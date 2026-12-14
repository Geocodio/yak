<?php

namespace App\DataTransferObjects;

/**
 * What one request to the app gave back, already redacted. `body` is null when the answer is not
 * text, `bodyBytes` is the size the app sent, and `error` is one of `timeout`, `unreachable`,
 * `canceled`, `too_large`, `url_too_large` (nothing was sent), `incomplete` or null. Only curl exits 6 and 7
 * are `unreachable`: any other failure without a status may have reached the app.
 */
final readonly class ApiCallResult
{
    /** @param  list<array{name: string, value: string}>  $headers */
    public function __construct(
        public ?int $status,
        public array $headers,
        public ?string $body,
        public int $bodyBytes,
        public bool $isBodyCut,
        public ?string $contentType,
        public ?int $durationMilliseconds,
        public ?string $error,
    ) {}

    public static function failed(string $error): self
    {
        return new self(null, [], null, 0, false, null, null, $error);
    }
}
