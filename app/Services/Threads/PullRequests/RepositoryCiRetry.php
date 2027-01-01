<?php

namespace App\Services\Threads\PullRequests;

use App\DataTransferObjects\TaskStop;
use App\Enums\HeldEventKind;
use App\Enums\NotificationType;
use App\Enums\TaskStatus;
use App\Jobs\SendNotificationJob;
use App\Jobs\Threads\OpenRepositoryPullRequestJob;
use App\Jobs\Threads\RetryRepositoryCiJob;
use App\Jobs\Threads\SettleCiFailureJob;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\CiFailure\KnownCiFixes;
use App\Services\DefaultBranchCi;
use App\Services\Stacks\ChildOutcomeRecorder;
use App\Services\TaskLogger;
use App\Services\Teleport\HeldEvents;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Acts on a CI result for one repo of a thread. Each repo has its own retry
 * budget (`ci_retry_count`), so one repo failing never spends another's; a
 * green result refills it. A red result on a branch behind the default branch
 * first updates the branch, since the failure may come from the stale base.
 */
class RepositoryCiRetry
{
    public function __construct(
        private readonly HeldEvents $heldEvents,
        private readonly DefaultBranchCi $defaultBranchCi,
        private readonly ChildOutcomeRecorder $subThreads,
        private readonly OptionalCheckFailures $optionalChecks,
        private readonly KnownCiFixes $knownFixes,
    ) {}

    /**
     * @param  list<array{name: string, state: string, durationSeconds?: ?int, excerpt?: ?string, url?: ?string, testClasses?: list<string>}>|null  $checks
     * @param  bool  $defersOptionalCheck  a red result is handed to {@see SettleCiFailureJob}, which asks GitHub whether the failing checks are required: for a caller that runs in a web request
     */
    public function handleResult(ThreadRepository $row, bool $passed, ?string $output, ?string $commitSha, ?array $checks = null, bool $defersOptionalCheck = false): void
    {
        if (! $row->isChangesRepo()) {
            return;
        }

        if ($checks !== null) {
            $row->forceFill(['ci_checks' => $checks])->save();
        }

        if (! $passed && $defersOptionalCheck) {
            SettleCiFailureJob::dispatch($row->id, $output, $commitSha);

            return;
        }

        // Checks the base branch does not require cannot stop a merge: a result that only fails those counts as green.
        if (! $passed && $this->onlyOptionalChecksFailed($row)) {
            $passed = true;
        }

        $headTask = YakTask::query()->where('thread_id', $row->thread_id)->latest('id')->first();

        if (! $passed && $headTask !== null && $this->heldEvents->holdIfDeviceOwned(
            $headTask,
            HeldEventKind::CiFailed,
            'CI failed on ' . RepositoryTurnPrompts::pullRequestReference($row),
            Str::limit((string) $output, 500),
            ['commit_sha' => $commitSha, 'repo' => $row->repo],
            $row->pull_request_url,
        )) {
            return;
        }

        // A new result ends an earlier wait on the default branch.
        $row->forceFill(['waiting_on_default_branch_at' => null, 'default_branch_wait_checks' => null])->save();

        if ($passed) {
            $row->forceFill(['ci_retry_count' => 0])->recordChecks('passing', $commitSha);

            if ($row->pull_request_url === null) {
                OpenRepositoryPullRequestJob::dispatch($row->id);
            } else {
                $this->settleCiFailure($row);
            }

            return;
        }

        $repository = Repository::query()->where('slug', $row->repo)->first();
        $synced = $repository === null ? null : $this->defaultBranchCi->syncStaleThreadBranch($row, $repository);

        if ($synced === true) {
            $row->forceFill(['last_commit_sha' => $commitSha ?? $row->last_commit_sha])->recordChecks('running');

            return;
        }

        $shared = $repository === null || $commitSha === null ? null : $this->defaultBranchCi->failuresSharedWithDefaultBranch($repository, $commitSha);

        // The branch caused none of this, so no turn starts: the branch is updated once the default branch passes.
        if ($shared !== null) {
            $row->forceFill(['waiting_on_default_branch_at' => now(), 'default_branch_wait_checks' => $shared, 'awaited_fix_task_ids' => null])->recordChecks('failing', $commitSha);

            if ($headTask !== null) {
                SendNotificationJob::dispatch($headTask, NotificationType::Progress, 'CI failed on ' . RepositoryTurnPrompts::pullRequestReference($row) . ', but ' . implode(', ', $shared) . " also fails on {$repository?->default_branch}. Not retrying; I'll update the branch once it passes there.");
            }

            return;
        }

        $fixes = $this->knownFixes->coveringAll($row->repo, array_values($row->ci_checks ?? []), $row->thread_id);

        // Another thread fixes all of it, so no turn starts here: the branch is updated once that fix merges.
        if ($fixes !== null) {
            $row->forceFill([
                'waiting_on_default_branch_at' => now(),
                'default_branch_wait_checks' => array_keys($fixes),
                'awaited_fix_task_ids' => KnownCiFixes::taskIds($fixes),
            ])->recordChecks('failing', $commitSha);

            if ($headTask !== null) {
                SendNotificationJob::dispatch($headTask, NotificationType::Progress, 'CI failed on ' . RepositoryTurnPrompts::pullRequestReference($row) . '. ' . KnownCiFixes::waitSentence($fixes));
            }

            return;
        }

        $row->recordChecks('failing', $commitSha);

        if ($row->ci_retry_count < (int) config('yak.max_attempts')) {
            $row->increment('ci_retry_count');
            RetryRepositoryCiJob::dispatch($row->id, $output, $synced === false ? $repository?->default_branch : null);

            return;
        }

        $this->giveUp($row, $headTask, 'after the retry limit');
    }

    /**
     * Passing CI on the open pull request of the primary repository answers a task that failed on CI. Failed can only move
     * to Retrying, so this takes both steps. The lock keeps a Retry that a person presses at the same moment.
     */
    public function settleCiFailure(ThreadRepository $row): void
    {
        if (! $row->isPrimary() || $row->ci_status !== 'passing') {
            return;
        }

        $settled = DB::transaction(function () use ($row): ?YakTask {
            $task = YakTask::query()->where('thread_id', $row->thread_id)->latest('id')->lockForUpdate()->first();

            if ($task?->status !== TaskStatus::Failed || ! TaskStop::isCiStop($task->stop_summary, $task->error_log)) {
                return null;
            }

            $task->update(['status' => TaskStatus::Retrying]);
            $task->update([
                'status' => TaskStatus::Success,
                'completed_at' => now(),
                'error_log' => null,
                'pr_url' => $task->pr_url ?? $row->pull_request_url,
                'pr_number' => $task->pr_number ?? $row->pull_request_number,
            ]);

            return $task;
        });

        if ($settled !== null) {
            TaskLogger::info($settled, 'CI passes now -- the earlier CI failure is settled');
        }
    }

    private function onlyOptionalChecksFailed(ThreadRepository $row): bool
    {
        $repository = Repository::query()->where('slug', $row->repo)->first();

        return $repository !== null && $this->optionalChecks->areAllOptional($repository, array_values($row->ci_checks ?? []), $row->pull_request_number);
    }

    /**
     * Nothing reported for the commit within the waiting time. The answer stays unknown (not green), the row stops waiting,
     * and the thread, or its main thread, hears it once.
     */
    public function handleNoResult(ThreadRepository $row, int $minutes): void
    {
        $row->forceFill(['ci_status' => null, 'ci_finished_at' => now()])->save();

        $thread = Thread::query()->withoutGlobalScopes()->find($row->thread_id);
        $headTask = YakTask::query()->where('thread_id', $row->thread_id)->latest('id')->first();

        if ($thread === null) {
            return;
        }

        $reference = RepositoryTurnPrompts::pullRequestReference($row);
        $stop = TaskStop::ciNeverReported($minutes, "No CI reported for the latest commit on {$reference}, so it is not marked as passed.");

        if ($thread->isChild()) {
            $this->subThreads->recordStopped($thread, $stop);
        } elseif ($headTask !== null) {
            SendNotificationJob::dispatch($headTask, NotificationType::Error, $stop->summary);
        }
    }

    /**
     * The default branch did not pass within the limit. The branch stops waiting, and the person hears it. A wait for a
     * fix has no limit while the fix is under way. Once it merged, the limit is for the update of the branch.
     */
    public function endOverdueDefaultBranchWaits(): void
    {
        $overdue = ThreadRepository::query()->where('waiting_on_default_branch_at', '<=', now()->subHours(DefaultBranchCi::WAIT_LIMIT_HOURS))->get()
            ->filter(fn (ThreadRepository $row): bool => match ($this->knownFixes->awaitedState($row)) {
                null => true,
                'merged' => $this->knownFixes->isMergeOlderThan($row, DefaultBranchCi::WAIT_LIMIT_HOURS),
                default => false,
            });

        foreach ($overdue as $row) {
            $isForFix = $this->knownFixes->awaitedState($row) !== null;
            $row->forceFill(['waiting_on_default_branch_at' => null, 'default_branch_wait_checks' => null])->save();
            $thread = Thread::query()->withoutGlobalScopes()->find($row->thread_id);

            if ($thread?->isOpen() === true && ! $row->hasEnded()) {
                $defaultBranch = Repository::query()->where('slug', $row->repo)->value('default_branch') ?? 'the default branch';
                $this->giveUp($row, YakTask::query()->where('thread_id', $row->thread_id)->latest('id')->first(), 'after ' . DefaultBranchCi::WAIT_LIMIT_HOURS . ' hours of ' . ($isForFix ? "trying to update the branch from {$defaultBranch}, which has the fix" : "waiting for {$defaultBranch} to pass"));
            }
        }
    }

    /**
     * A turn that had to fix the checks and left them red made no commit, so no new result comes: this is the last word.
     * A branch that waits for the default branch had no such turn, and goes on by itself.
     */
    public function afterTurn(TaskRun $run): void
    {
        if (! RepositoryTurnPrompts::isCiFailure($run->prompt)) {
            return;
        }

        ThreadRepository::query()->where('thread_id', $run->thread_id)->where('ci_status', 'failing')->whereNull('waiting_on_default_branch_at')->get()
            ->filter(fn (ThreadRepository $row): bool => $row->isChangesRepo() && $row->hasOpenPullRequest())
            ->each(fn (ThreadRepository $row) => $this->giveUp($row, $run->task, 'and Yak found nothing to change'));
    }

    /**
     * Nobody works on the failure any more: the channel of the task hears it, and for a sub-thread its main thread too.
     */
    private function giveUp(ThreadRepository $row, ?YakTask $headTask, string $why): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($row->thread_id);

        if ($headTask === null || $thread === null) {
            return;
        }

        $message = 'CI is still failing on ' . RepositoryTurnPrompts::pullRequestReference($row) . " {$why}.";

        SendNotificationJob::dispatch($headTask, NotificationType::Error, $message);

        if ($thread->isChild()) {
            $failing = array_column(array_filter($row->ci_checks ?? [], fn (array $check): bool => $check['state'] === 'failing'), 'name');
            $this->subThreads->recordStopped($thread, TaskStop::ciStillFailing($row->ci_retry_count, $failing, $message));
        }
    }
}
