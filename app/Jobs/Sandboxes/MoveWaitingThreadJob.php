<?php

namespace App\Jobs\Sandboxes;

use App\Services\Threads\WaitingThreadMove;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Saves the work of a waiting thread and deletes its sandbox, so another server can take it. The mark of a job that dies
 * runs out by itself, about when its lock of the sandbox does.
 */
class MoveWaitingThreadJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = DrainSandboxJob::TIMEOUT_SECONDS;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public readonly int $threadId, public readonly string $mark)
    {
        // The same workers as a drain: sandboxes and previews wake on yak-deployments.
        $this->onQueue('yak-one-shots');
    }

    public function handle(WaitingThreadMove $move): void
    {
        $move->move($this->threadId, $this->mark);
    }
}
