<?php

namespace App\DataTransferObjects;

use App\Enums\TurnMessageState;
use App\Services\ClaudeAccounts\AccountFailure;
use App\Services\ClaudeAccounts\ClaudeApiError;

final readonly class TurnTrackerChange
{
    /**
     * @param  array<string, TurnMessageState>  $uuidStates  only the UUIDs whose state moved in this call
     * @param  array<string, array{input: int, output: int, cache_read: int, cache_creation: int, cost_usd: float}>  $modelUsage  tokens and cost per model since the last result
     */
    public function __construct(
        public bool $ended = false,
        public array $uuidStates = [],
        public int $resultCount = 0,
        public ?AccountFailure $failure = null,
        public float $costDeltaUsd = 0.0,
        public bool $waitingOnBackgroundTask = false,
        public array $modelUsage = [],
        public ?ClaudeApiError $apiError = null,
    ) {}

    public static function none(): self
    {
        return new self;
    }
}
