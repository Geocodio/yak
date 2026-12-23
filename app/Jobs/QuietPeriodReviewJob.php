<?php

namespace App\Jobs;

use App\Actions\StartSecondRound;
use App\Channels\GitHub\AppService;
use App\Models\Repository;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class QuietPeriodReviewJob implements ShouldQueue
{
    use Queueable;

    /** The queue's workers give one try, and GitHub can fail for a moment. */
    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(
        public readonly int $repositoryId,
        public readonly int $prNumber,
        public readonly string $headSha,
    ) {
        // Telling whether new commits need a review can take many GitHub calls, more than the `default` queue allows.
        $this->onQueue('yak-interactive');
    }

    public function handle(AppService $github, StartSecondRound $startSecondRound): void
    {
        $repository = Repository::find($this->repositoryId);

        if ($repository === null || ! $repository->is_active) {
            return;
        }

        $installationId = (int) config('yak.channels.github.installation_id');
        $pullRequest = $github->getPullRequestOrFail($installationId, $repository->github_full_name, $this->prNumber);

        if ($pullRequest === null || ($pullRequest['head']['sha'] ?? null) !== $this->headSha) {
            return;
        }

        if (! $github->allCheckRunsCompleted($installationId, $repository->github_full_name, $this->headSha)) {
            return;
        }

        $startSecondRound->handle($repository, $pullRequest, 'quiet_period');
    }
}
