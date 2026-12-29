<?php

namespace App\Jobs;

use App\Enums\ThreadSandboxState;
use App\Exceptions\SandboxServerUnreachable;
use App\Models\Thread;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Mints new GitHub tokens for a running sandbox before its credentials marker lapses, so a terminal or SSH session
 * opened on an idle sandbox finds the tokens current and opens at once instead of waiting for a wake job.
 */
class RenewRunningSandboxTokensJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 600;

    public function __construct(public readonly int $threadId)
    {
        $this->onQueue('yak-deployments');
    }

    public function uniqueId(): string
    {
        return (string) $this->threadId;
    }

    /**
     * Queues a renewal for every open thread whose own sandbox is running.
     */
    public static function dispatchForRunningSandboxes(): void
    {
        Thread::query()->withoutGlobalScopes()
            ->where('sandbox_state', ThreadSandboxState::Running)
            ->get()
            ->filter(fn (Thread $thread): bool => $thread->isOpen() && ! $thread->sharesParentSandbox())
            ->each(fn (Thread $thread) => self::dispatch($thread->id));
    }

    public function handle(ThreadGitHubCredentials $credentials): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($this->threadId);

        if ($thread === null || ! $thread->isOpen() || $thread->sandbox_state !== ThreadSandboxState::Running) {
            return;
        }

        $credentials->expire($thread);

        try {
            $credentials->ensureFresh($thread);
        } catch (SandboxServerUnreachable) {
            // The tokens count as expired, so the next wake or turn writes them once the server is back.
        }
    }
}
