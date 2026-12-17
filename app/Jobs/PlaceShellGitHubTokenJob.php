<?php

namespace App\Jobs;

use App\Enums\ThreadSandboxState;
use App\Exceptions\ShellNotReady;
use App\Exceptions\ShellUserMissing;
use App\Models\Thread;
use App\Models\User;
use App\Services\Ssh\SandboxAuthorizedKeys;
use App\Services\Ssh\ShellGitHubCredentials;
use App\Services\Ssh\SshAccess;
use App\Services\Threads\ThreadAccess;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Gives a person's shell user in a thread's sandbox their git identity and GitHub token (see
 * {@see ShellGitHubCredentials}). Queued when they open a shell, and again when their token was refreshed. A sandbox
 * that is still waking, or a shell user a key sync has not made yet, is tried again shortly.
 */
class PlaceShellGitHubTokenJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /** Covers a sandbox that takes a couple of minutes to wake. */
    public int $tries = 10;

    public int $timeout = 120;

    public int $uniqueFor = 60;

    public function __construct(public readonly int $threadId, public readonly int $userId)
    {
        $this->onQueue('yak-interactive');
    }

    public function uniqueId(): string
    {
        return "{$this->threadId}:{$this->userId}";
    }

    public function handle(ShellGitHubCredentials $credentials, SandboxAuthorizedKeys $keys, SshAccess $access, ThreadAccess $threads): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($this->threadId);
        $user = User::query()->find($this->userId);

        if ($thread === null || $user === null || ! $access->canOpenShell($user, $thread) || ! $threads->canDrive($user, $thread)) {
            return;
        }

        if ($thread->sandbox_state !== ThreadSandboxState::Running) {
            $this->release(15);

            return;
        }

        try {
            $credentials->place($user, $thread);
        } catch (ShellUserMissing) {
            try {
                $keys->sync($thread);
                $credentials->place($user, $thread);
            } catch (ShellNotReady|ShellUserMissing) {
                $this->release(15);
            }
        }
    }
}
