<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('automations:drain-events')]
#[Description('Start the runs that waiting events of automations ask for')]
/**
 * Owner: events
 */
class DrainAutomationEventsCommand extends Command
{
    public function handle(): int
    {
        return self::SUCCESS;
    }
}
