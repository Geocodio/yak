<?php

namespace App\Jobs\Automations;

use App\Models\Automation;
use App\Services\Automations\AutomationNotice;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Tells the person who made an automation one sentence about it, by push, Slack or email, outside the request that noticed it.
 */
class TellAutomationCreatorJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $automationId, public string $sentence) {}

    public function handle(AutomationNotice $notice): void
    {
        $automation = Automation::query()->find($this->automationId);

        if ($automation !== null) {
            $notice->tellCreator($automation, $this->sentence);
        }
    }
}
