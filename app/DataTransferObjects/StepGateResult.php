<?php

namespace App\DataTransferObjects;

/**
 * What the steps before an agent found: whether the agent runs, what it gets as data, and one line for the person.
 */
final readonly class StepGateResult
{
    public function __construct(
        public bool $shouldRun,
        public ?string $payload,
        public string $say,
    ) {}
}
