<?php

namespace App\Jobs;

use App\Channels\GitHub\AppService;
use App\Services\Threads\PullRequests\ConflictFixes;
use App\Services\Threads\PullRequests\PullRequestFacts;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Copies GitHub's mergeable_state for one pull request onto its thread
 * repository rows, with whether the base branch requires status checks and an approval. GitHub computes the state lazily, so a null
 * answer is retried, and a conflict with the base branch has Yak fix it. A burst of check events for one pull request collapses into one run.
 */
class RefreshPullRequestMergeabilityJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $uniqueFor = 10;

    public function __construct(public string $repoFullName, public int $prNumber)
    {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return "{$this->repoFullName}#{$this->prNumber}";
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [15, 30, 60, 120];
    }

    public function handle(AppService $github, PullRequestFacts $facts): void
    {
        $pullRequest = $github->getPullRequest((int) config('yak.channels.github.installation_id'), $this->repoFullName, $this->prNumber);

        $facts->recordPullRequest($pullRequest + ['number' => $this->prNumber], $this->repoFullName);

        $this->recordRequiredChecks($github, $facts, (string) data_get($pullRequest, 'base.ref', ''));
        $facts->refreshReviewDecision($this->repoFullName, $this->prNumber);

        if (($pullRequest['mergeable'] ?? null) === null) {
            if ($this->attempts() < $this->tries) {
                $this->release($this->backoff()[$this->attempts() - 1]);
            }

            return;
        }

        foreach ($facts->rowsFor($this->repoFullName, $this->prNumber) as $row) {
            $row->pull_request_mergeable_state = (string) ($pullRequest['mergeable_state'] ?? 'unknown');
            $row->save();

            if ($row->pull_request_mergeable_state === 'dirty') {
                app(ConflictFixes::class)->notice($row);
            }
        }
    }

    /**
     * Leaves the stored answer unchanged when GitHub cannot say.
     */
    private function recordRequiredChecks(AppService $github, PullRequestFacts $facts, string $baseBranch): void
    {
        if ($baseBranch === '') {
            return;
        }

        try {
            $hasRequiredChecks = $github->hasRequiredStatusChecks((int) config('yak.channels.github.installation_id'), $this->repoFullName, $baseBranch);
        } catch (Throwable) {
            return;
        }

        foreach ($facts->rowsFor($this->repoFullName, $this->prNumber) as $row) {
            $row->base_has_required_checks = $hasRequiredChecks;
            $row->save();
        }
    }
}
