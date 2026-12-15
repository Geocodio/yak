<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Ssh\GitHubKeyDirectory;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Reads a person's public keys from GitHub when the cached copy is out of date, so a shell, an SSH lookup or a
 * jump-host key check never waits on GitHub. A fresh copy makes the run a no-op.
 */
class RefreshGitHubKeysJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 60;

    public int $uniqueFor = 60;

    public function __construct(public readonly int $userId)
    {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return (string) $this->userId;
    }

    public function handle(GitHubKeyDirectory $github): void
    {
        $user = User::query()->find($this->userId);

        if ($user !== null) {
            $github->refresh($user);
        }
    }
}
