<?php

namespace App\Services\Threads\Repos;

use App\Channels\GitHub\AppService;
use App\Enums\CoOwnerRequestStatus;
use App\Enums\RepositoryRole;
use App\Enums\TaskStatus;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\CoOwner\CoOwnerGate;
use Throwable;

/**
 * A repository that joined a thread gets the same co-owner check as a primary one,
 * and the check counts only for the commit it judged. A primary row that opens a later pull request goes through
 * `holds` as well, judged like the first one.
 */
class JoinedRepositoryGate
{
    public function __construct(private readonly CoOwnerGate $gate, private readonly AppService $github) {}

    public function appliesTo(ThreadRepository $row): bool
    {
        return $row->role !== RepositoryRole::Primary;
    }

    /**
     * True when the pull request of this row waits for a co-owner.
     */
    public function holds(Thread $thread, ThreadRepository $row, Repository $repository): bool
    {
        $task = $thread->pullRequestTask();

        if ($task === null || $row->branch === null) {
            return false;
        }

        $head = $this->headOf($repository, $row->branch);
        $this->releaseJudgedBefore($task, $repository, $head);

        $request = $this->gate->hold($task, $repository, $row->branch, ! $this->appliesTo($row), $row->id);

        if ($request !== null && $request->judged_commit_sha === null) {
            $request->update(['judged_commit_sha' => $head]);
        }

        return $request !== null;
    }

    /**
     * Whether an approval still covers the branch as it is now.
     */
    public function isStillJudged(CoOwnerRequest $request, ThreadRepository $row, Repository $repository): bool
    {
        return $row->branch !== null
            && $row->repo === $repository->slug
            && $request->judged_commit_sha !== null
            && $request->judged_commit_sha === $this->headOf($repository, $row->branch);
    }

    /**
     * A pending request judged an earlier commit: it is replaced, so the new work is judged again.
     */
    private function releaseJudgedBefore(YakTask $task, Repository $repository, ?string $head): void
    {
        $stale = CoOwnerRequest::query()
            ->where('task_id', $task->id)
            ->where('repository_id', $repository->id)
            ->where('status', CoOwnerRequestStatus::Pending)
            ->get()
            ->filter(fn (CoOwnerRequest $request): bool => $request->judged_commit_sha !== $head);

        if ($stale->isEmpty()) {
            return;
        }

        CoOwnerRequest::query()->whereKey($stale->modelKeys())->update(['status' => CoOwnerRequestStatus::Superseded, 'decided_at' => now()]);
        YakTask::query()->whereKey($task->id)->where('status', TaskStatus::AwaitingCoOwner)->update(['status' => TaskStatus::Success->value]);
        $task->refresh();
    }

    private function headOf(Repository $repository, string $branch): ?string
    {
        try {
            return $this->github->getBranchHeadSha((int) config('yak.channels.github.installation_id'), (string) $repository->github_full_name, $branch);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }
}
