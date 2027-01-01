<?php

namespace App\Services\Threads\PullRequests;

use App\Enums\RepositoryRole;
use App\Jobs\RefreshPullRequestMergeabilityJob;
use App\Jobs\Threads\RefreshSiblingBlocksJob;
use App\Jobs\Threads\SyncLinearIssuesJob;
use App\Models\ArmedMerge;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\Threads\ThreadCloser;
use App\Services\Walkthroughs\WalkthroughTurn;
use Carbon\CarbonInterface;

/**
 * Keeps the per-repo pull request state on `thread_repositories` current and
 * closes a thread once every one of its pull requests has ended and at least one was merged.
 */
class ThreadPullRequestSync
{
    public function __construct(private readonly ThreadCloser $closer, private readonly MergeContinuation $continuation) {}

    /**
     * The `opened` webhook can arrive before the number is written and find no row, so the review
     * facts come from the creation response here, and the mergeability refresh is queued.
     *
     * @param  array<string, mixed>  $pullRequest  the GitHub API response the number came from
     */
    public function recordOpened(ThreadRepository $row, int $number, string $url, string $title, array $pullRequest = []): void
    {
        $this->recordOpen($row, $number, $url, $title, $pullRequest, true);

        try {
            if ($row->thread !== null) {
                app(WalkthroughTurn::class)->startAfterPullRequest($row->thread);
            }
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    /**
     * A person opened this pull request, so Yak records it and starts no walkthrough for its description.
     *
     * @param  array<string, mixed>  $pullRequest  the GitHub API response
     */
    public function recordLinked(ThreadRepository $row, array $pullRequest): void
    {
        $this->recordOpen($row, (int) $pullRequest['number'], (string) $pullRequest['html_url'], (string) ($pullRequest['title'] ?? ''), $pullRequest, false);
    }

    /**
     * @param  array<string, mixed>  $pullRequest
     */
    private function recordOpen(ThreadRepository $row, int $number, string $url, string $title, array $pullRequest, bool $openedByYak): void
    {
        $row->forceFill([
            'pull_request_is_draft' => (bool) ($pullRequest['draft'] ?? false),
            'pull_request_head_sha' => $pullRequest['head']['sha'] ?? $row->pull_request_head_sha,
            // With nothing known about the checks, the head is a commit that waits for them.
            'last_pushed_sha' => $row->last_pushed_sha ?? ($row->ci_status === null ? $pullRequest['head']['sha'] ?? null : null),
            'pull_request_opened_at' => $row->pull_request_opened_at ?? $pullRequest['created_at'] ?? now(),
            'pull_request_number' => $number,
            'pull_request_url' => $url,
            'pull_request_opened_by_yak' => $openedByYak,
            'pull_request_author_login' => $pullRequest['user']['login'] ?? $row->pull_request_author_login,
            'pull_request_title' => $title,
            'pull_request_state' => 'open',
            'pull_request_closed_at' => null,
        ])->save();

        RefreshSiblingBlocksJob::dispatch($row->thread_id);
        RefreshPullRequestMergeabilityJob::dispatch(Repository::githubNameFor($row->repo), $number);
    }

    /**
     * Mirrors what CI said about a commit of a task chain onto its thread's primary repo row.
     *
     * @param  'running'|'passing'|'failing'  $status
     */
    public function recordPrimaryCiStatus(YakTask $task, string $status, ?string $commitSha = null): void
    {
        if ($task->thread_id === null) {
            return;
        }

        ThreadRepository::query()
            ->where('thread_id', $task->thread_id)
            ->where('role', RepositoryRole::Primary->value)
            ->get()
            ->each(fn (ThreadRepository $row) => $row->recordChecks($status, $commitSha));
    }

    /**
     * @param  int|null  $mergedByUserId  the Yak user who merged on GitHub
     */
    public function recordOutcome(ThreadRepository $row, bool $merged, ?CarbonInterface $at = null, ?int $mergedByUserId = null): void
    {
        // Merged on GitHub before Yak did it: what the person chose with their waiting merge still counts. A merge in Yak
        // names who merged, and the choice that waits is not theirs.
        $waiting = $merged && $row->merge_keeps_open === null && $row->merged_by_user_id === null ? ArmedMerge::query()->open()->where('thread_repository_id', $row->id)->whereNotNull('keeps_open')->latest('id')->first() : null;
        $chosenBy = $waiting?->user_id;

        $row->forceFill([
            'merge_keeps_open' => $merged ? $row->merge_keeps_open ?? $waiting?->keeps_open : null,
            'merged_by_user_id' => $merged ? $chosenBy ?? $row->merged_by_user_id ?? $mergedByUserId : null,
            'pull_request_state' => $merged ? 'merged' : 'closed',
            'pull_request_closed_at' => $row->pull_request_closed_at ?? $at ?? now(),
            'waiting_on_default_branch_at' => null,
            'default_branch_wait_checks' => null,
        ])->save();
        app(ArmedMerges::class)->pullRequestEnded($row, $merged);

        // Yak can push a commit in the moment before it hears of the end; the pull request does not have that commit.
        if ($row->last_pushed_sha !== null && $row->thread !== null) {
            $row->leaveEndedPullRequest($row->thread, $row->last_pushed_sha);
            $row->save();
        }

        RefreshSiblingBlocksJob::dispatch($row->thread_id);
    }

    /**
     * A reopened pull request goes back to open on its row and on every task and review that recorded its end.
     */
    public function recordReopened(string $pullRequestUrl): void
    {
        $rows = ThreadRepository::query()->where('pull_request_url', $pullRequestUrl)->get();

        foreach ($rows as $row) {
            $row->forceFill(['pull_request_state' => 'open', 'pull_request_closed_at' => null])->save();
            RefreshSiblingBlocksJob::dispatch($row->thread_id);
        }

        YakTask::query()->where('pr_url', $pullRequestUrl)->update(['pr_merged_at' => null, 'pr_closed_at' => null]);
        PrReview::query()->where('pr_url', $pullRequestUrl)->update(['pr_merged_at' => null, 'pr_closed_at' => null]);
    }

    /**
     * The family closes when its last pull request ends, wherever in the family that is, and at least one was merged.
     * Pull requests that were all closed without a merge leave it open: only a person can say that work is abandoned.
     * Context rows never carry a PR and are ignored.
     * A family that stays open for work the agent named goes on with it.
     */
    public function closeThreadIfAllEnded(Thread $thread): void
    {
        $rootId = $thread->root_thread_id ?? $thread->id;
        $family = Thread::query()->withoutGlobalScopes()->where(fn ($members) => $members->whereKey($rootId)->orWhere('root_thread_id', $rootId))->get();

        $states = ThreadRepository::query()
            ->whereIn('thread_id', $family->pluck('id'))
            ->where('role', '!=', 'context')
            ->whereNotNull('pull_request_state')
            ->pluck('pull_request_state');

        if ($states->contains('open') || ! $states->contains('merged')) {
            return;
        }

        $this->closer->close($thread, 'pr_merged');

        // Each close asks the family guard again, so a thread whose family still has work stays open.
        foreach ($family as $member) {
            $this->closer->close($member->refresh(), 'pr_merged');
        }

        SyncLinearIssuesJob::familyMerged($thread->rootThread());
        $this->continuation->start($thread);
    }
}
