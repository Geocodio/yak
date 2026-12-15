<?php

namespace App\Jobs;

use App\Jobs\Concerns\ReportsToActionRun;
use App\Models\User;
use App\Services\Ssh\GitHubKeyDirectory;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Reads a person's public keys from GitHub. Without an action run it refreshes only a copy that is out of date, so
 * a shell, an SSH lookup or a jump-host key check never waits on GitHub; a fresh copy makes it a no-op. With an
 * action run (the Refresh button of the SSH keys page) it always asks GitHub and reports the outcome to the run.
 */
class RefreshGitHubKeysJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable, ReportsToActionRun;

    public const RUN_KIND = 'ssh-keys.refresh';

    public int $tries = 1;

    public int $timeout = 60;

    public int $uniqueFor = 60;

    public function __construct(public readonly int $userId, public readonly ?int $actionRunId = null)
    {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return "{$this->userId}:" . ($this->actionRunId ?? 0);
    }

    public function handle(GitHubKeyDirectory $directory): void
    {
        $user = User::query()->find($this->userId);

        if ($this->actionRunId === null) {
            if ($user !== null) {
                $directory->refresh($user);
            }

            return;
        }

        $run = $this->pendingRun();

        if ($run === null) {
            return;
        }

        if ($user === null) {
            $run->fail('Your account could not be found.');

            return;
        }

        $run->heartbeat('Asking GitHub for your keys…');
        $sync = $directory->refresh($user, true);

        if ($sync->status === 'error') {
            $run->fail($sync->last_error ?: 'GitHub did not answer. Try again.');

            return;
        }

        $run->succeed(['status' => $sync->status]);
    }
}
