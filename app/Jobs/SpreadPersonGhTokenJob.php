<?php

namespace App\Jobs;

use App\Enums\ThreadSandboxState;
use App\Models\Thread;
use App\Services\Threads\Repos\ThreadGhIdentity;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * A refresh ends the person's previous GitHub token, so every running sandbox whose `gh` carries it gets the new one.
 * Each sandbox is installed by its own job, so one failing install does not strand the others.
 */
class SpreadPersonGhTokenJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 30;

    public function __construct(public readonly int $userId)
    {
        $this->onQueue('yak-interactive');
    }

    public function uniqueId(): string
    {
        return (string) $this->userId;
    }

    public function handle(): void
    {
        Thread::query()->withoutGlobalScopes()
            ->where('sandbox_state', ThreadSandboxState::Running)
            ->get()
            ->filter(fn (Thread $thread): bool => $thread->isOpen()
                && ! $thread->sharesParentSandbox()
                && ThreadGhIdentity::for($thread)->key() === "person:{$this->userId}")
            ->each(fn (Thread $thread) => InstallThreadGhTokenJob::dispatch($thread->id));
    }
}
