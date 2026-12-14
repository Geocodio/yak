<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A test key could not be made or read. The message is a sentence for a person,
 * redacted, at most 300 characters, and never holds the key.
 */
class TestKeyUnavailable extends RuntimeException
{
    public const PREFIX = 'The test key could not be made.';

    public static function because(string $reason): self
    {
        return new self(mb_substr(self::PREFIX . ' ' . $reason, 0, 300));
    }
}
