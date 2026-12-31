<?php

namespace App\Jobs\Reviews;

use App\Channels\GitHub\GitHubAsPerson;
use App\Exceptions\GitHubNeedsToken;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\Threads\ThreadActionJob;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\User;
use App\Services\Remote\RemoteAudience;
use App\Services\Reviews\PullRequestSync;
use App\Services\Reviews\ReviewReads;
use App\Services\Threads\PullRequests\PullRequestFacts;

/**
 * Asks somebody to review a pull request, as the person who picked them.
 */
class AskForReviewJob extends ThreadActionJob
{
    public int $timeout = 120;

    public function __construct(int $actionRunId, public readonly int $userId, public readonly int $repositoryId, public readonly int $number, public readonly string $login)
    {
        parent::__construct($actionRunId);
    }

    public static function kindFor(int $repositoryId, int $number): string
    {
        return "review.ask:{$repositoryId}:{$number}";
    }

    protected function failureMessage(): string
    {
        return 'Yak could not ask for the review.';
    }

    protected function perform(ActionRun $run): void
    {
        $user = User::query()->findOrFail($this->userId);
        $repository = Repository::query()->withoutGlobalScopes()->findOrFail($this->repositoryId);

        try {
            $outcome = app(GitHubAsPerson::class)->requestReviewers($user, $repository->github_full_name, $this->number, [$this->login]);
        } catch (GitHubNeedsToken $exception) {
            throw new ThreadActionRefused('needs_token', $exception->getMessage());
        }

        if (! $outcome['ok']) {
            throw new ThreadActionRefused('refused', $outcome['message'] ?? 'GitHub refused the request.');
        }

        app(PullRequestFacts::class)->recordReviewRequest($repository->github_full_name, $this->number, $this->login, true);
        rescue(fn () => ReviewReads::refreshPull($user, $repository, $this->number));
        RemoteAudience::forUser($user, ['pull', 'draft'])->notify();
        $run->succeed(['login' => $this->login]);
        PullRequestSync::syncNow($repository, $this->number);
    }
}
