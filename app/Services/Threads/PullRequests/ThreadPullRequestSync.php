<?php

namespace App\Services\Threads\PullRequests;

use App\Enums\RepositoryRole;
use App\Jobs\RefreshPullRequestMergeabilityJob;
use App\Jobs\Threads\RefreshSiblingBlocksJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\Threads\ThreadCloser;
use Carbon\CarbonInterface;

/**
 * Keeps the per-repo pull request state on `thread_repositories` current and
 * closes a thread once every one of its pull requests has ended.
 */
class ThreadPullRequestSync
{
    public function __construct(private readonly ThreadCloser $closer) {}

    /**
     * The `opened` webhook can arrive before the number is written and find no row, so the review
     * facts come from the creation response here, and the mergeability refresh is queued.
     *
     * @param  array<string, mixed>  $pullRequest  the GitHub API response the number came from
     */
    public function recordOpened(ThreadRepository $row, int $number, string $url, string $title, array $pullRequest = []): void
    {
        $row->forceFill([
            'pull_request_is_draft' => (bool) ($pullRequest['draft'] ?? false),
            'pull_request_head_sha' => $pullRequest['head']['sha'] ?? $row->pull_request_head_sha,
            'pull_request_opened_at' => $row->pull_request_opened_at ?? $pullRequest['created_at'] ?? now(),
            'pull_request_number' => $number,
            'pull_request_url' => $url,
            'pull_request_title' => $title,
            'pull_request_state' => 'open',
            'pull_request_closed_at' => null,
        ])->save();

        RefreshSiblingBlocksJob::dispatch($row->thread_id);
        RefreshPullRequestMergeabilityJob::dispatch(Repository::githubNameFor($row->repo), $number);
    }

    /**
     * Mirrors a task chain's CI status onto its thread's primary repo row.
     */
    public function recordPrimaryCiStatus(YakTask $task, string $status): void
    {
        if ($task->thread_id === null) {
            return;
        }

        ThreadRepository::query()
            ->where('thread_id', $task->thread_id)
            ->where('role', RepositoryRole::Primary->value)
            ->update(['ci_status' => $status]);
    }

    public function recordOutcome(ThreadRepository $row, bool $merged, ?CarbonInterface $at = null): void
    {
        $row->forceFill([
            'pull_request_state' => $merged ? 'merged' : 'closed',
            'pull_request_closed_at' => $row->pull_request_closed_at ?? $at ?? now(),
        ])->save();

        RefreshSiblingBlocksJob::dispatch($row->thread_id);
    }

    /**
     * A reopened pull request goes back to open on its row and on every task that recorded its end.
     */
    public function recordReopened(string $pullRequestUrl): void
    {
        $rows = ThreadRepository::query()->where('pull_request_url', $pullRequestUrl)->get();

        foreach ($rows as $row) {
            $row->forceFill(['pull_request_state' => 'open', 'pull_request_closed_at' => null])->save();
            RefreshSiblingBlocksJob::dispatch($row->thread_id);
        }

        YakTask::query()->where('pr_url', $pullRequestUrl)->update(['pr_merged_at' => null, 'pr_closed_at' => null]);
    }

    /**
     * Context rows never carry a PR and are ignored. The reason is
     * `pr_merged` when at least one pull request merged, else `pr_closed`.
     */
    public function closeThreadIfAllEnded(Thread $thread): void
    {
        $states = ThreadRepository::query()
            ->where('thread_id', $thread->id)
            ->where('role', '!=', 'context')
            ->whereNotNull('pull_request_state')
            ->pluck('pull_request_state');

        if ($states->isEmpty() || $states->contains('open')) {
            return;
        }

        $awaitsPullRequest = ThreadRepository::query()
            ->where('thread_id', $thread->id)
            ->where('role', '!=', 'context')
            ->whereNotNull('last_pushed_sha')
            ->whereNull('pull_request_state')
            ->exists();

        if ($awaitsPullRequest) {
            return;
        }

        $this->closer->close($thread, $states->contains('merged') ? 'pr_merged' : 'pr_closed');
    }
}
