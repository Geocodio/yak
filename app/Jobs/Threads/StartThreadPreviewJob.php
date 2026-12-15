<?php

namespace App\Jobs\Threads;

use App\Models\Thread;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class StartThreadPreviewJob implements ShouldQueue
{
    use Queueable;

    /** Waits for the dev server to answer its health probe, which outlasts the default queue's 30 second limit. */
    public int $timeout = 900;

    public function __construct(public readonly Thread $thread)
    {
        $this->onQueue('yak-deployments');
    }

    public function handle(ThreadPreviewDevServer $devServer, ThreadSandbox $sandbox): void
    {
        try {
            $devServer->runColdStart($this->thread);
        } finally {
            // The frozen container keeps the dev server, so a pause after the probe is enough; an open preview or session keeps it awake.
            $sandbox->pauseIfIdle($this->thread->refresh());
        }
    }
}
