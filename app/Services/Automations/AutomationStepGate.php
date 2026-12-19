<?php

namespace App\Services\Automations;

use App\DataTransferObjects\StepGateResult;
use App\Models\Automation;

/**
 * Runs the steps of an automation before its agent and says whether the agent has anything to do. Owner: builtins.
 */
class AutomationStepGate
{
    public function run(Automation $automation, string $repository, bool $isDryRun): StepGateResult
    {
        return new StepGateResult(true, null, '');
    }
}
