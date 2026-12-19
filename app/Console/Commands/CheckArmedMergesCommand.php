<?php

namespace App\Console\Commands;

use App\Jobs\Threads\CheckArmedMergeJob;
use App\Models\ArmedMerge;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('yak:armed-merges:check')]
#[Description('Queue a check of every merge that waits for checks and was not checked in the last two minutes')]
class CheckArmedMergesCommand extends Command
{
    /** Webhooks check a merge as soon as something changes; this catches what a webhook missed. */
    public const int RECHECK_AFTER_SECONDS = 120;

    public function handle(): int
    {
        $ids = ArmedMerge::query()
            ->where('state', 'armed')
            ->where(fn ($query) => $query->whereNull('checked_at')->orWhere('checked_at', '<', now()->subSeconds(self::RECHECK_AFTER_SECONDS)))
            ->pluck('id');

        foreach ($ids as $id) {
            CheckArmedMergeJob::dispatch((int) $id);
        }

        $this->info("Queued {$ids->count()} armed merge checks.");

        return self::SUCCESS;
    }
}
