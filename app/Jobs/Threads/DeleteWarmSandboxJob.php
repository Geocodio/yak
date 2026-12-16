<?php

namespace App\Jobs\Threads;

use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Deletes a warm sandbox nobody holds any more. A container this misses is found by the sweep in yak:warm-sandboxes. */
class DeleteWarmSandboxJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 120;

    public function __construct(public string $container) {}

    public function handle(SandboxManager $sandboxes): void
    {
        if ($sandboxes instanceof IncusThreadSandboxManager) {
            $sandboxes->deleteContainer($this->container);
        }
    }
}
