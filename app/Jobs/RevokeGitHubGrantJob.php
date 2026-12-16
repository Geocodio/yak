<?php

namespace App\Jobs;

use App\Channels\GitHub\GitHubUserTokens;
use App\Enums\ThreadSandboxState;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\Repos\ThreadGhIdentity;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Ends a person's GitHub authorization after they disconnected, and moves the running sandboxes that carried their
 * token to read-only access. The token travels encrypted because the person's columns are already cleared.
 */
class RevokeGitHubGrantJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 120;

    public function __construct(public readonly int $userId, #[\SensitiveParameter] public readonly string $accessToken)
    {
        $this->onQueue('yak-deployments');
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 30, 120, 300];
    }

    public function handle(GitHubUserTokens $tokens): void
    {
        Thread::query()->withoutGlobalScopes()
            ->where('sandbox_state', ThreadSandboxState::Running)
            ->get()
            ->filter(fn (Thread $thread): bool => $thread->isOpen()
                && ! $thread->sharesParentSandbox()
                && ThreadGhIdentity::for($thread)->person?->id === $this->userId)
            ->each(fn (Thread $thread) => InstallThreadGhTokenJob::dispatch($thread->id));

        $tokens->revokeGrant((new User)->forceFill(['github_access_token' => $this->accessToken]));
    }
}
