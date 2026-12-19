<?php

namespace App\Jobs;

use App\Actions\StartSecondRound;
use App\Channels\GitHub\AppService;
use App\Models\Repository;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Answers a `/yak review` comment: starts the review, or posts why none started. GitHub errors are retried, and
 * when every try fails the person is told to ask again, so the comment never goes unanswered.
 */
class AnswerReviewRequestJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(
        public readonly int $repositoryId,
        public readonly int $prNumber,
    ) {
        $this->onQueue('default');
    }

    public function handle(AppService $github, StartSecondRound $startSecondRound): void
    {
        $repository = Repository::find($this->repositoryId);

        if ($repository === null) {
            return;
        }

        $installationId = (int) config('yak.channels.github.installation_id');
        $pullRequest = $github->getPullRequestOrFail($installationId, $repository->github_full_name, $this->prNumber);

        $refusal = $pullRequest === null
            ? 'No review started: GitHub did not return this pull request.'
            : $startSecondRound->forComment($repository, $pullRequest);

        if ($refusal !== null) {
            $github->commentOnPullRequest($installationId, $repository->github_full_name, $this->prNumber, $refusal);
        }
    }

    public function failed(Throwable $exception): void
    {
        $repository = Repository::find($this->repositoryId);

        report($exception);

        if ($repository !== null) {
            app(AppService::class)->commentOnPullRequest(
                (int) config('yak.channels.github.installation_id'),
                $repository->github_full_name,
                $this->prNumber,
                'No review started: GitHub did not answer. Try `/yak review` again in a few minutes.',
            );
        }
    }
}
