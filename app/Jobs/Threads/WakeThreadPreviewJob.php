<?php

namespace App\Jobs\Threads;

use App\Models\Thread;
use App\Services\Threads\Preview\ThreadPreviewWaker;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Brings a thread's sandbox and dev server up for a preview visit. The visit gets the waking page at once;
 * the page's status poll shows the steps this job moves through. One job per thread is pending at a time.
 */
class WakeThreadPreviewJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    public bool $failOnTimeout = true;

    public int $uniqueFor = 900;

    public function __construct(public readonly int $threadId, public readonly bool $retryFailure = false)
    {
        $this->onQueue('yak-deployments');
    }

    public function uniqueId(): string
    {
        return (string) $this->threadId;
    }

    public function handle(ThreadPreviewWaker $waker): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($this->threadId);

        if ($thread !== null) {
            $waker->wake($thread, $this->retryFailure);
        }
    }
}
