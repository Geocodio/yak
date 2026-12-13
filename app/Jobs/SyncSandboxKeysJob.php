<?php

namespace App\Jobs;

use App\Enums\ThreadSandboxState;
use App\Models\Thread;
use App\Services\Ssh\SandboxAuthorizedKeys;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Rewrites a running sandbox's authorized_keys after the people a thread is shared with changed, so a person
 * who lost access loses shell access too. A sandbox that is not running keeps its file until an SSH connection
 * wakes it and rewrites it (a turn that wakes it does not); the SSH lookup refuses a removed person's new
 * connections whatever the file says. The git token follows, because a thread that became private may not push.
 */
class SyncSandboxKeysJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [5, 30, 60, 300];

    public function __construct(public readonly Thread $thread) {}

    public function handle(SandboxAuthorizedKeys $authorizedKeys): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($this->thread->id);

        if ($thread === null || ! $thread->isOpen() || $thread->sandbox_state !== ThreadSandboxState::Running) {
            return;
        }

        // Neither step waits for the other: a failure of one must not leave the old keys or the old token.
        try {
            $authorizedKeys->sync($thread);
        } finally {
            app(ThreadGitHubCredentials::class)->renew($thread);
        }
    }
}
