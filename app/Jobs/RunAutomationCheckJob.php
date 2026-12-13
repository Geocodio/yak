<?php

namespace App\Jobs;

use App\Models\Automation;
use App\Services\Automations\AutomationCheck;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Reads the number of one check. A check that fails waits for its next time.
 */
class RunAutomationCheckJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public int $automationId)
    {
        $this->onQueue('yak-poll');
    }

    public function handle(AutomationCheck $check): void
    {
        $automation = Automation::query()->find($this->automationId);

        if ($automation !== null && $automation->is_active) {
            $check->run($automation);
        }
    }
}
