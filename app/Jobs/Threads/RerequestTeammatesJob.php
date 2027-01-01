<?php

namespace App\Jobs\Threads;

use App\Channels\GitHub\GitHubAsPerson;
use App\Exceptions\GitHubNeedsToken;
use App\Exceptions\ThreadActionRefused;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\ReviewAddressRound;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\PullRequests\PullRequestFacts;
use App\Services\Threads\ThreadPageRevision;

/**
 * Asks somebody who commented to look at the pull request again, as the person who pressed the button. Yak never asks by
 * itself: only a press queues this.
 */
class RerequestTeammatesJob extends ThreadActionJob
{
    public static function kind(int $rowId, string $login): string
    {
        return "ask-again:{$rowId}:" . strtolower($login);
    }

    /**
     * @param  int  $roundId  the last round of fixes, 0 when nothing was fixed
     * @param  bool  $isAfterUsageLimit  always false; a job that the previous release queued can carry true
     */
    public function __construct(public readonly int $roundId, public readonly bool $isAfterUsageLimit, int $actionRunId, public readonly int $rowId, public readonly int $personId, public readonly string $login)
    {
        parent::__construct($actionRunId);
    }

    /**
     * A job that the previous release queued has no person behind it, so it asks nobody.
     */
    public function handle(): void
    {
        if (array_key_exists('personId', get_object_vars($this))) {
            parent::handle();
        }
    }

    protected function failureMessage(): string
    {
        return 'Yak could not ask on GitHub.';
    }

    protected function perform(ActionRun $run): void
    {
        $row = ThreadRepository::query()->findOrFail($this->rowId);
        $person = User::query()->findOrFail($this->personId);
        $repoFullName = Repository::githubNameFor($row->repo);

        try {
            $outcome = app(GitHubAsPerson::class)->requestReviewers($person, $repoFullName, (int) $row->pull_request_number, [$this->login]);
        } catch (GitHubNeedsToken $exception) {
            throw new ThreadActionRefused('needs_token', $exception->getMessage());
        }

        if (! $outcome['ok']) {
            throw new ThreadActionRefused('refused', $outcome['message'] ?? 'GitHub refused the request.');
        }

        app(PullRequestFacts::class)->recordReviewRequest($repoFullName, (int) $row->pull_request_number, $this->login, true);
        ReviewAddressRound::query()->whereKey($this->roundId)->update(['rerequested_at' => now()]);
        ThreadPageRevision::bumpForPullRequest((string) $row->pull_request_url);
    }
}
