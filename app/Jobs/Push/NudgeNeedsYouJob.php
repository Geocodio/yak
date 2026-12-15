<?php

namespace App\Jobs\Push;

use App\Services\Push\Desktop\NeedsYouNudges;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Tells the Macs of each person whose needs-you number changed.
 */
class NudgeNeedsYouJob implements ShouldQueueAfterCommit
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct()
    {
        $this->onQueue('default');
    }

    public function handle(NeedsYouNudges $nudges): void
    {
        $nudges->run();
    }
}
