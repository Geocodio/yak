<?php

namespace App\Jobs\Threads;

use App\Services\Threads\Secrets\SandboxSecrets;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Takes a removed key out of the sandboxes of a thread family. The proxy refuses it already.
 */
class RemoveThreadSecretJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public readonly int $rootThreadId)
    {
        $this->onQueue('yak-interactive');
    }

    public function handle(SandboxSecrets $sandboxes): void
    {
        $sandboxes->ensureFamily($this->rootThreadId);
    }
}
