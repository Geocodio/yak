<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('automations:sweep-questions')]
#[Description('Nudge the runs of automations that wait too long for an answer')]
/**
 * Owner: lifecycle
 */
class SweepAutomationQuestionsCommand extends Command
{
    public function handle(): int
    {
        return self::SUCCESS;
    }
}
