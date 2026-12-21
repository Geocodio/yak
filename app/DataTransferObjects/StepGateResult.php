<?php

namespace App\DataTransferObjects;

use App\Services\Automations\Steps\ScriptResult;

/**
 * What the steps before an agent found: whether the agent runs, what it gets as data, one line for the person, whether a step broke, and how a script step ended.
 */
final readonly class StepGateResult
{
    public function __construct(
        public bool $shouldRun,
        public ?string $payload,
        public string $say,
        public bool $hasFailed = false,
        public ?ScriptResult $script = null,
    ) {}
}
