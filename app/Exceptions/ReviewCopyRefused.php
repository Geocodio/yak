<?php

namespace App\Exceptions;

use RuntimeException;

/** A copy cannot start for a reason that a person can read, and that a second try does not change. */
class ReviewCopyRefused extends RuntimeException
{
    /**
     * @param  'closed'|'no_recipe'|'refused'  $reason
     */
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
