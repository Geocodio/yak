<?php

namespace App\Jobs;

use App\Enums\ThreadSandboxState;
use App\Exceptions\SandboxServerUnreachable;
use App\Models\Thread;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Rewrites one running sandbox's GitHub tokens so its `gh` carries the person's newly refreshed token.
 */
class InstallThreadGhTokenJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public int $uniqueFor = 60;

    public function __construct(public readonly int $threadId)
    {
        $this->onQueue('yak-interactive');
    }

    public function uniqueId(): string
    {
        return (string) $this->threadId;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 30];
    }

    public function handle(ThreadGitHubCredentials $credentials): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($this->threadId);

        if ($thread === null || ! $thread->isOpen() || $thread->sandbox_state !== ThreadSandboxState::Running) {
            return;
        }

        try {
            $credentials->install($thread);
        } catch (SandboxServerUnreachable) {
            // A failed write leaves the tokens marked as expired, so the next wake or turn writes them once the server is back.
        }
    }
}
