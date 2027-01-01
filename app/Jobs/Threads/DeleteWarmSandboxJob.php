<?php

namespace App\Jobs\Threads;

use App\DataTransferObjects\SandboxReference;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Deletes a warm sandbox nobody holds any more. A container this misses is found by the sweep in yak:warm-sandboxes. */
class DeleteWarmSandboxJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 120;

    /** Null is the main server. Not promoted: a job that an earlier release queued has no value for it. */
    public ?string $server = null;

    public function __construct(public string $container, ?string $server = null)
    {
        $this->server = $server;
    }

    public function handle(SandboxManager $sandboxes): void
    {
        if ($sandboxes instanceof IncusThreadSandboxManager) {
            $sandboxes->deleteContainer((string) new SandboxReference($this->server ?? SandboxReference::LOCAL, $this->container));
        }
    }
}
