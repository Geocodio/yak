<?php

namespace App\Exceptions;

use App\Enums\ReviewFailureKind;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * A deep review step failed. The message is the short reason the author sees
 * on the pull request, free of internals.
 */
class DeepReviewFailed extends RuntimeException
{
    public bool $isUsageLimit = false;

    public ?ReviewFailureKind $kind = null;

    public ?CarbonImmutable $resetsAt = null;

    /**
     * The shared Claude account hit its usage limit: an account condition, not a fault to report.
     */
    public static function usageLimit(?CarbonImmutable $resetsAt = null): self
    {
        $exception = new self('The Claude account reached its usage limit.');
        $exception->isUsageLimit = true;
        $exception->kind = ReviewFailureKind::UsageLimit;
        $exception->resetsAt = $resetsAt;

        return $exception;
    }

    /**
     * A step that failed for a reason of the given kind, with the reason the author sees.
     */
    public static function of(ReviewFailureKind $kind, string $reason, ?\Throwable $previous = null): self
    {
        $exception = new self($reason, previous: $previous);
        $exception->kind = $kind;

        return $exception;
    }
}
