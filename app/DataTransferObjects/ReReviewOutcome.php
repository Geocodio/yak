<?php

namespace App\DataTransferObjects;

use App\Models\YakTask;

/**
 * What asking for a review did: the task to show and the sentence to flash (an error when `isError`).
 */
final readonly class ReReviewOutcome
{
    public function __construct(
        public YakTask $task,
        public bool $isError,
        public string $sentence,
    ) {}
}
