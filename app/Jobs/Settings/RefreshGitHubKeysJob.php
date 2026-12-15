<?php

namespace App\Jobs\Settings;

use App\Jobs\Concerns\ReportsToActionRun;
use App\Models\User;
use App\Services\Ssh\GitHubKeyDirectory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Fetches the public keys on a person's GitHub account, for the Refresh button on the SSH keys page.
 */
class RefreshGitHubKeysJob implements ShouldQueue
{
    use Queueable, ReportsToActionRun;

    public const RUN_KIND = 'ssh-keys.refresh';

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public readonly int $userId, public readonly int $actionRunId)
    {
        $this->onQueue('default');
    }

    public function handle(GitHubKeyDirectory $directory): void
    {
        $run = $this->run();
        $user = User::query()->find($this->userId);

        if ($user === null) {
            $run?->fail('Your account could not be found.');

            return;
        }

        $run?->heartbeat('Asking GitHub for your keys…');
        $sync = $directory->refresh($user, true);

        if ($sync->status === 'error') {
            $run?->fail($sync->last_error ?: 'GitHub did not answer. Try again.');

            return;
        }

        $run?->succeed(['status' => $sync->status]);
    }
}
