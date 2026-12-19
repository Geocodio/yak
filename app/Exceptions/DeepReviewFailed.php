<?php

namespace App\Exceptions;

use App\DataTransferObjects\TaskStop;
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

    public ?TaskStop $stop = null;

    public ?ReviewFailureKind $kind = null;

    public ?CarbonImmutable $resetsAt = null;

    /**
     * The Claude account cannot run the review, for its usage limit or a rejected secret: an account condition, not a
     * fault to report.
     */
    public static function accountStopped(TaskStop $stop): self
    {
        $exception = new self($stop->summary);
        $exception->stop = $stop;
        $exception->isUsageLimit = TaskStop::isUsageLimitStop($stop);
        $exception->kind = ReviewFailureKind::classify($stop->summary, $stop);
        $exception->resetsAt = $exception->isUsageLimit ? $stop->resetsAt : null;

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
