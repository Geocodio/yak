<?php

namespace App\Exceptions;

use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * The Claude account is too close to its 5-hour limit to start a deep review.
 * The job releases itself until the window resets; the plan stays pending.
 */
class DeepReviewHeld extends RuntimeException
{
    public function __construct(public readonly CarbonImmutable $until)
    {
        parent::__construct("Deep review held until {$until->toIso8601String()}");
    }
}
