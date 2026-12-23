<?php

namespace App\Jobs;

use App\Actions\StartSecondRound;
use App\Channels\GitHub\AppService;
use App\Models\Repository;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Starts the next review of a pull request whose review threads are all resolved. Telling whether its new commits need
 * one can take many GitHub calls, more than the short limit of a webhook job allows.
 */
class StartSecondRoundJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $repositoryId, public readonly int $prNumber, public readonly string $trigger)
    {
        $this->onQueue('yak-interactive');
    }

    public function handle(AppService $github, StartSecondRound $startSecondRound): void
    {
        $repository = Repository::find($this->repositoryId);

        if ($repository === null || ! $repository->is_active) {
            return;
        }

        $pullRequest = $github->getPullRequestOrFail((int) config('yak.channels.github.installation_id'), $repository->github_full_name, $this->prNumber);

        if ($pullRequest !== null) {
            $startSecondRound->handle($repository, $pullRequest, $this->trigger);
        }
    }
}
