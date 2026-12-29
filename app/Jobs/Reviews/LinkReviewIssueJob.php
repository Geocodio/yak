<?php

namespace App\Jobs\Reviews;

use App\Channels\Linear\LinearIssueClient;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\Threads\ThreadActionJob;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\User;
use App\Services\Linear\LinearTickets;
use App\Services\Remote\RemoteAudience;
use App\Services\Reviews\ReviewIssues;
use App\Services\Reviews\ReviewReads;

/**
 * Attaches a pull request to an issue in Linear, which is what links the two for everybody.
 */
class LinkReviewIssueJob extends ThreadActionJob
{
    public int $timeout = 60;

    public function __construct(int $actionRunId, public readonly int $userId, public readonly int $repositoryId, public readonly int $number, public readonly string $identifier)
    {
        parent::__construct($actionRunId);
    }

    public static function kindFor(int $repositoryId, int $number): string
    {
        return "review.link-issue:{$repositoryId}:{$number}";
    }

    protected function failureMessage(): string
    {
        return 'Yak could not link the issue.';
    }

    protected function perform(ActionRun $run): void
    {
        $user = User::query()->findOrFail($this->userId);
        $repository = Repository::query()->withoutGlobalScopes()->findOrFail($this->repositoryId);
        $pull = ReviewReads::knownPull($user, $repository, $this->number) ?? throw new ThreadActionRefused('pull_unknown', 'Yak does not know this pull request yet. Try again in a moment.');
        $client = app(LinearIssueClient::class);
        $issue = $client->lookup($this->identifier)->snapshot;

        if ($issue === null || ! app(LinearTickets::class)->isOpenTo($user) || ! app(LinearTickets::class)->canSee($user, $issue)) {
            throw new ThreadActionRefused('issue_unknown', 'Linear did not find this issue.');
        }

        if ($client->addThreadAttachment($issue->id, "{$pull['title']} (#{$this->number})", $pull['url']) === null) {
            throw new ThreadActionRefused('refused', 'Linear did not take the link.');
        }

        ReviewIssues::forget($repository, $this->number, $pull);
        RemoteAudience::forUser($user, ['issues'])->notify();
        $run->succeed(['identifier' => $this->identifier]);
    }
}
