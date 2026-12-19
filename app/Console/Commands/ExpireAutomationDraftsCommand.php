<?php

namespace App\Console\Commands;

use App\Services\Automations\AutomationHandOff;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('automations:expire-drafts')]
#[Description('Expire the drafts of automations that nobody started or skipped in 7 days')]
/**
 * Owner: handoff
 */
class ExpireAutomationDraftsCommand extends Command
{
    public function handle(AutomationHandOff $handOff): int
    {
        $this->info("Expired {$handOff->expireDrafts()} drafts.");

        return self::SUCCESS;
    }
}
