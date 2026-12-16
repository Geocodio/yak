<?php

namespace App\Exceptions;

use RuntimeException;

/** The sandbox has not been prepared for people's shells yet; the prepare job is queued and the next try works. */
class ShellNotReady extends RuntimeException
{
    public const SENTENCE = 'The sandbox is being prepared';

    public function __construct()
    {
        parent::__construct(self::SENTENCE . ' for shells. Try again in a moment.');
    }
}
