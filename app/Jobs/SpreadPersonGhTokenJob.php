<?php

namespace App\Jobs;

use App\Enums\ThreadSandboxState;
use App\Models\Thread;
use App\Services\Threads\Repos\ThreadGhIdentity;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * A refresh ends the person's previous GitHub token, so every running sandbox whose `gh` carries it gets the new one.
 */
class SpreadPersonGhTokenJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 30;

    public function __construct(public readonly int $userId)
    {
        $this->onQueue('yak-deployments');
    }

    public function uniqueId(): string
    {
        return (string) $this->userId;
    }

    public function handle(ThreadGitHubCredentials $credentials): void
    {
        Thread::query()->withoutGlobalScopes()
            ->where('sandbox_state', ThreadSandboxState::Running)
            ->get()
            ->filter(fn (Thread $thread): bool => $thread->isOpen()
                && ! $thread->sharesParentSandbox()
                && ThreadGhIdentity::for($thread)->key() === "person:{$this->userId}")
            ->each(fn (Thread $thread) => $credentials->install($thread));
    }
}
