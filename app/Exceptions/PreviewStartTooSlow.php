<?php

namespace App\Exceptions;

use RuntimeException;

/** A start that has a time limit of its own reached it, or one command reached the limit of its recipe. */
class PreviewStartTooSlow extends RuntimeException
{
    /**
     * @param  int  $seconds  the limit that passed
     * @param  bool  $isWholeStart  the limit of the whole start, not of one command
     */
    public function __construct(public readonly string $phase, public readonly int $seconds, public readonly bool $isWholeStart)
    {
        parent::__construct("The start took too long (phase={$phase}).");
    }
}
