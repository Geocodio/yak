<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A deep review step failed. The message is the short reason the author sees
 * on the pull request, free of internals.
 */
class DeepReviewFailed extends RuntimeException
{
    public bool $isUsageLimit = false;

    /**
     * The shared Claude account hit its usage limit: an account condition, not a fault to report.
     */
    public static function usageLimit(): self
    {
        $exception = new self('The Claude account reached its usage limit.');
        $exception->isUsageLimit = true;

        return $exception;
    }
}
