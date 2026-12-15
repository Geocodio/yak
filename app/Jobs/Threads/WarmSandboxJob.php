<?php

namespace App\Jobs\Threads;

use App\Services\Threads\WarmSandboxes;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Copies and starts a sandbox while a person types a new thread. A failure marks the warm-up failed; it is not tried again. */
class WarmSandboxJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Copy, start and a fetch bounded at 30 seconds, above the default worker's 30. */
    public int $timeout = 120;

    public function __construct(public int $warmupId) {}

    public function handle(WarmSandboxes $warmSandboxes): void
    {
        $warmSandboxes->prepare($this->warmupId);
    }
}
