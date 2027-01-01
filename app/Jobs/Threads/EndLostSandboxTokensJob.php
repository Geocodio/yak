<?php

namespace App\Jobs\Threads;

use App\Services\Threads\Repos\ThreadGitHubCredentials;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

/** Tries again to end the GitHub tokens in a sandbox that was given up, while GitHub does not answer. */
class EndLostSandboxTokensJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 120;

    public function __construct(public readonly int $threadId)
    {
        $this->onQueue('yak-interactive');
    }

    /** The token of a person lives this long, one of Yak an hour. */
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
        if (! $credentials->endLostTokens($this->threadId)) {
            throw new RuntimeException('A GitHub token of a sandbox that was given up is still live');
        }
    }
}
