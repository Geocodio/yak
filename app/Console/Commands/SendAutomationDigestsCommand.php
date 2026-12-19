<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('automations:send-digests')]
#[Description('Send each person the digest of their automations at their chosen time')]
/**
 * Owner: ledger
 */
class SendAutomationDigestsCommand extends Command
{
    public function handle(): int
    {
        return self::SUCCESS;
    }
}
