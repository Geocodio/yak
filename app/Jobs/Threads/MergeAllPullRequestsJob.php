<?php

namespace App\Jobs\Threads;

use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\PullRequests\MergeOrder;
use App\Services\Threads\PullRequests\PullRequestMerger;

/**
 * "Merge all": merges the open pull requests that have a head in `seenHeadShas`, in the stored merge order, one after the other, and stops
 * at the first one that does not merge. The result lists what merged and, when it stopped, the pull request and
 * the merge result that says why.
 *
 * Result: `{outcome: 'merged'|'stopped'|'needs_token', merged: list<{rowId, number, repo, method, branchDeleted}>, stoppedAt: ?{rowId, number, repo, result: MergeResult}, closesThread?: bool}`.
 * `closesThread` (on a full merge) says whether the last merge ends the thread, so the page can leave it at once.
 */
class MergeAllPullRequestsJob extends ThreadActionJob
{
    public const KIND = 'pull-request.merge-all';

    /** Not promoted: a job that an older release queued has no value for it. */
    public ?bool $keepsOpen = null;

    /**
     * @param  array<int, string>  $seenHeadShas  head commit the person saw, by repository row id; only these pull requests merge
     */
    public function __construct(int $actionRunId, public readonly int $threadId, public readonly int $userId, public readonly array $seenHeadShas, public readonly ?string $method, ?bool $keepsOpen = null)
    {
        parent::__construct($actionRunId);
        $this->keepsOpen = $keepsOpen;
    }

    protected function failureMessage(): string
    {
        return 'Yak could not merge the pull requests. Try again in a moment.';
    }

    protected function perform(ActionRun $run): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->findOrFail($this->threadId);
        $user = User::query()->findOrFail($this->userId);
        $rows = app(MergeOrder::class)->forThread($thread)->filter(fn (ThreadRepository $row): bool => $row->hasOpenPullRequest() && array_key_exists($row->id, $this->seenHeadShas));
        $merged = [];
        $closesThread = false;

        foreach ($rows as $row) {
            $run->heartbeat("Merging #{$row->pull_request_number}");
            $result = app(PullRequestMerger::class)->attempt($user, $row, $this->seenHeadShas[$row->id] ?? '', $this->method, false, keepsOpen: $this->keepsOpen);

            if ($result['outcome'] !== 'merged') {
                $run->succeed([
                    'outcome' => $result['outcome'] === 'needs_token' ? 'needs_token' : 'stopped',
                    'merged' => $merged,
                    'stoppedAt' => ['rowId' => $row->id, 'number' => $row->pull_request_number, 'repo' => Repository::githubNameFor($row->repo), 'result' => $result],
                ]);

                return;
            }

            $closesThread = $result['closesThread'];
            $merged[] = ['rowId' => $row->id, 'number' => $row->pull_request_number, 'repo' => Repository::githubNameFor($row->repo), 'method' => $result['method'], 'branchDeleted' => $result['branchDeleted']];
        }

        $run->succeed(['outcome' => 'merged', 'merged' => $merged, 'stoppedAt' => null, 'closesThread' => $closesThread]);
    }
}
