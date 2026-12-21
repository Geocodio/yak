<?php

namespace App\DataTransferObjects;

/**
 * What the steps before an agent found: whether the agent runs, what it gets as data, one line for the person, and whether a step broke.
 */
final readonly class StepGateResult
{
    public function __construct(
        public bool $shouldRun,
        public ?string $payload,
        public string $say,
        public bool $hasFailed = false,
    ) {}
}
