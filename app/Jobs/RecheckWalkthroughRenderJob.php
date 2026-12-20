<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Queued by the previous release to refresh a thread whose state said it was rendering a walkthrough. The state no
 * longer depends on the render, so this queues one state pass and the stored state catches up.
 */
class RecheckWalkthroughRenderJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $threadId) {}

    public function handle(): void
    {
        RecordThreadStatesJob::dispatchFor($this->threadId);
    }
}
