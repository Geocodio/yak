<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Queued with a delay when a walkthrough recording lands. A thread waits for its video before it asks for review, and a
 * render that dies without saving a video or a failure leaves nothing that would re-check the thread. Once the wait has
 * run out this queues a state pass, so the thread still moves to Review for you and its push goes out.
 *
 * A job of its own, because the unique lock of RecordThreadStatesJob would drop a delayed pass queued beside the
 * immediate one.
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
