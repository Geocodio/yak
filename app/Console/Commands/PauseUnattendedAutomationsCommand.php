<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('automations:pause-unattended')]
#[Description('Pause the automations whose work nobody looked at for too long')]
/**
 * Owner: handoff
 */
class PauseUnattendedAutomationsCommand extends Command
{
    public function handle(): int
    {
        return self::SUCCESS;
    }
}
