<?php

namespace App\Jobs;

use App\Services\Ssh\ShellGitHubCredentials;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Takes a person's GitHub token back from every sandbox where they no longer have a shell open, and renews the ones
 * still in use (see {@see ShellGitHubCredentials::sweep()}).
 */
class SweepShellGitHubTokensJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public int $uniqueFor = 300;

    public function __construct()
    {
        $this->onQueue('yak-interactive');
    }

    public function handle(ShellGitHubCredentials $credentials): void
    {
        $credentials->sweep();
    }
}
