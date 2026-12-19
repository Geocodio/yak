<?php

namespace App\Console\Commands;

use App\Services\Automations\AutomationFollowUps;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('automations:start-follow-ups')]
#[Description('Start the follow-up runs that automations asked for and whose day has come')]
/**
 * Owner: handoff
 */
class StartAutomationFollowUpsCommand extends Command
{
    public function handle(AutomationFollowUps $followUps): int
    {
        $this->info("Started {$followUps->startDue()} follow-up runs.");

        return self::SUCCESS;
    }
}
