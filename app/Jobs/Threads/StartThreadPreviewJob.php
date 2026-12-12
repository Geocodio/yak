<?php

namespace App\Jobs\Threads;

use App\Models\Thread;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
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

    public function handle(ThreadPreviewDevServer $devServer): void
    {
        $devServer->runColdStart($this->thread);
    }
}
