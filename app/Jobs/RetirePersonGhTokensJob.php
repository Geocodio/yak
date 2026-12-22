<?php

namespace App\Jobs;

use App\Models\Thread;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Tries again to end the GitHub user tokens a thread's sandbox held after a turn, when GitHub or the lock was away.
 */
class RetirePersonGhTokensJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** One job per thread tries until the token is confirmed ended; the person token itself lives eight hours. */
    public int $uniqueFor = 3600;

    public int $timeout = 120;

    public function __construct(public readonly int $threadId)
    {
        $this->onQueue('yak-interactive');
    }

    public function uniqueId(): string
    {
        return (string) $this->threadId;
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(8);
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 30, 120, 300];
    }

    public function handle(ThreadGitHubCredentials $credentials): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($this->threadId);

        if ($thread === null) {
            $credentials->retryPersonTokensOfDeleted($this->threadId);

            return;
        }

        $credentials->retryPersonTokens($thread);
    }
}
