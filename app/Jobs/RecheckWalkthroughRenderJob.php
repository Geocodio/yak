<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Nothing queues this any more: a thread no longer waits for its walkthrough video. The class stays so a job queued by
 * the previous release still loads, and it does nothing.
 */
class RecheckWalkthroughRenderJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $threadId) {}

    public function handle(): void {}
}
