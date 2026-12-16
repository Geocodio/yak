<?php

namespace App\Jobs;

use App\Models\Thread;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Tries again to end the GitHub user tokens a thread's sandbox held after a turn, when GitHub or the lock was away.
 */
class RetirePersonGhTokensJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 120;

    public function __construct(public readonly int $threadId)
    {
        $this->onQueue('yak-deployments');
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 30, 120, 300];
    }

    public function handle(ThreadGitHubCredentials $credentials): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($this->threadId);

        if ($thread !== null) {
            $credentials->retryPersonTokens($thread);
        }
    }
}
