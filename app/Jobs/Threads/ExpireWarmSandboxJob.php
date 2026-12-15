<?php

namespace App\Jobs\Threads;

use App\Services\Threads\WarmSandboxes;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Queued with a delay to one second after a lease ends, at every ask and renewal, so a sandbox whose holders walked away
 * goes within about 61 seconds whatever the scheduler does. A renewal since makes it a no-op.
 */
class ExpireWarmSandboxJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $warmupId) {}

    public function handle(WarmSandboxes $warmSandboxes): void
    {
        $warmSandboxes->expire($this->warmupId);
    }
}
