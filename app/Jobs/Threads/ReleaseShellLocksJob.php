<?php

namespace App\Jobs\Threads;

use App\Enums\ThreadSandboxState;
use App\Jobs\SyncSandboxKeysJob;
use App\Models\Thread;
use App\Services\Ssh\ShellLocks;
use App\Services\Ssh\SshAccess;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * After a person's turn: opens the shells it froze, once the person's GitHub token is confirmed ended, and writes
 * the other people's keys back into the sandbox. A turn that is still running for the same person leaves the lock.
 * Also swept every minute, so a shell never stays frozen when this job was lost.
 */
class ReleaseShellLocksJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 3600;

    public function __construct(public readonly int $threadId)
    {
        $this->onQueue('yak-interactive');
    }

    public static function dispatchForLockedThreads(): void
    {
        foreach (ShellLocks::lockedThreadIds() as $threadId) {
            self::dispatch($threadId);
        }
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
        return [5, 15, 30, 120, 300];
    }

    public function handle(ShellLocks $locks): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($this->threadId);

        if ($thread === null) {
            return;
        }

        $locks->release($thread);

        // The keys of the other people were left out of the file during the turn.
        if ($thread->sandbox_state === ThreadSandboxState::Running && app(SshAccess::class)->turnPerson($thread) === null) {
            rescue(fn () => SyncSandboxKeysJob::dispatch($thread));
        }
    }
}
