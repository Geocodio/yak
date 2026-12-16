<?php

namespace App\Channels\Sentry;

use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * A Sentry call that did not succeed. The message is the text Sentry gave (its `detail`), so a person can read it.
 */
class SentryApiException extends RuntimeException
{
    public static function from(Response $response): self
    {
        $detail = $response->json('detail');

        return new self(is_string($detail) && $detail !== '' ? $detail : "Sentry answered HTTP {$response->status()}.", $response->status());
    }
}
