<?php

namespace App\Actions;

use App\Enums\TaskStatus;
use App\Facades\Telemetry;
use App\Jobs\Deployments\ResolvePreviewRepairJob;
use App\Jobs\Threads\CloseEndedThreadJob;
use App\Models\Artifact;
use App\Models\CiFailureClaim;
use App\Models\PreviewRepair;
use App\Models\PrReview;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\AutomationMergeRate;
use App\Services\CiFailure\CiFailureOutcome;
use App\Services\CiFailure\CiFailureTaskCreator;
use App\Services\PreviewRepair\PreviewFailureReporter;
use App\Services\Threads\PullRequests\ThreadPullRequestSync;
use App\Services\Threads\Reviews\ReviewAddressFlow;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Support\Collection;

/**
 * Stamp a PR's merge or close onto every task in its follow-up chain and
 * every review of it, and emit the `pr.merged` / `pr.closed` event with
 * how long the PR was open. Used by the GitHub webhook and by the hourly
 * reconciler that catches deliveries the webhook missed.
 */
class RecordPullRequestOutcome
{
    /**
     * @return bool False when nothing in Yak knows this PR.
     */
    public function record(
        string $prUrl,
        bool $merged,
        DateTimeInterface|string|null $mergedAt = null,
        DateTimeInterface|string|null $closedAt = null,
        string $via = 'webhook',
        ?int $humanCommits = null,
        ?string $mergeCommitSha = null,
        ?string $mergedByLogin = null,
    ): bool {
        if ($prUrl === '') {
            return false;
        }

        $tasks = YakTask::where('pr_url', $prUrl)->orderBy('id')->get();
        $prReviews = PrReview::where('pr_url', $prUrl)->get();

        $rows = ThreadRepository::query()->where('pull_request_url', $prUrl)->get();

        if ($tasks->isEmpty() && $prReviews->isEmpty() && $rows->isEmpty()) {
            return false;
        }

        $mergedAt = $merged ? now()->parse($mergedAt ?? now()) : null;
        $closedAt = now()->parse($closedAt ?? $mergedAt ?? now());

        // Stamp the whole follow-up chain (children share the root's pr_url) so
        // the merged/closed guard (prIsOpen) is correct for every task in the
        // conversation, not just the first row found.
        $column = $merged ? 'pr_merged_at' : 'pr_closed_at';
        $stampedTaskIds = $tasks->filter(fn (YakTask $task): bool => $task->{$column} === null)->pluck('id');

        YakTask::whereIn('id', $stampedTaskIds)->update([
            $column => $merged ? $mergedAt : $closedAt,
            'pr_state_checked_at' => now(),
        ]);

        // A pull request that ended needs no more CI work: its tasks stop waiting for the default branch,
        // and a task still waiting for CI on a merged one is done.
        YakTask::whereIn('id', $tasks->pluck('id'))->whereNotNull('waiting_on_default_branch_at')
            ->update(['waiting_on_default_branch_at' => null, 'default_branch_wait_checks' => null]);

        if ($merged) {
            YakTask::whereIn('id', $tasks->pluck('id'))->where('status', TaskStatus::AwaitingCi)
                ->update(['status' => TaskStatus::Success, 'completed_at' => now()]);
        }

        // A screenshot link lasts only while its pull request is open.
        Artifact::query()
            ->whereIn('yak_task_id', $tasks->flatMap(fn (YakTask $task) => $task->conversation())->pluck('id')->unique())
            ->where('role', 'screenshot')
            ->whereNotNull('public_token')
            ->get()
            ->each(fn (Artifact $artifact) => $artifact->revokePublicToken());

        if ($humanCommits !== null) {
            YakTask::where('pr_url', $prUrl)->update(['human_commits' => $humanCommits]);
        }

        foreach ($prReviews as $review) {
            $updates = ['pr_closed_at' => $closedAt];
            if ($merged) {
                $updates['pr_merged_at'] = $mergedAt;
            }
            $review->update($updates);
        }

        $mergedByUserId = blank($mergedByLogin) ? null : User::query()->whereRaw('lower(github_login) = ?', [strtolower($mergedByLogin)])->value('id');
        $this->closeThreads($tasks, $rows, $merged, $closedAt, $mergedByUserId);
        rescue(fn () => app(AutomationMergeRate::class)->checkAfterOutcome($rows));
        rescue(fn () => app(ReviewAddressFlow::class)->pullRequestEnded($prUrl, $merged));

        if ($merged && $mergeCommitSha !== null) {
            CiFailureClaim::query()
                ->whereIn('yak_task_id', $tasks->where('source', CiFailureTaskCreator::SOURCE)->pluck('id'))
                ->update(['fix_merge_sha' => $mergeCommitSha]);
        }

        // A fix whose pull request was closed unmerged counts as a failed
        // attempt, so the next red run waits out the backoff.
        if (! $merged) {
            CiFailureClaim::query()
                ->whereIn('yak_task_id', $tasks->where('source', CiFailureTaskCreator::SOURCE)->whereIn('id', $stampedTaskIds)->pluck('id'))
                ->get()
                ->each(fn (CiFailureClaim $claim) => $claim->recordFailedAttempt(CiFailureOutcome::PullRequestClosed->value));
        }

        $root = $tasks->first();

        // A merged preview repair fixes the previews it was opened for, so
        // they are rebuilt, once, the first time the merge is recorded.
        if ($merged && $root !== null && $root->source === PreviewFailureReporter::SOURCE && $stampedTaskIds->contains($root->id)) {
            $previewRepairId = PreviewRepair::query()->where('yak_task_id', $root->id)->value('id');

            if ($previewRepairId !== null) {
                ResolvePreviewRepairJob::dispatch((int) $previewRepairId);
            }
        }

        // One outcome event per PR, on the task that opened it, only the
        // first time the outcome is recorded.
        if ($root !== null && $stampedTaskIds->contains($root->id)) {
            $openedAt = $root->pr_opened_at ?? $root->completed_at ?? $root->created_at;
            $endedAt = $merged ? $mergedAt : $closedAt;

            Telemetry::record($merged ? 'pr.merged' : 'pr.closed', [
                'via' => $via,
                'pr_number' => $root->pr_number,
                'follow_ups' => max(0, $tasks->count() - 1),
                'human_commits' => $humanCommits,
                'reviews' => $prReviews->count(),
                'request_to_outcome_ms' => $root->created_at !== null && $endedAt !== null
                    ? max(0, $endedAt->getTimestampMs() - $root->created_at->getTimestampMs())
                    : null,
            ], task: $root, durationMs: $openedAt !== null && $endedAt !== null
                ? max(0, $endedAt->getTimestampMs() - $openedAt->getTimestampMs())
                : null);
        }

        return true;
    }

    /**
     * Records the outcome on the matching repo rows and queues the close of each thread, which happens once none of
     * its pull requests is still open and one was merged. A thread whose task has no repo row (older data) closes on
     * the merge. The close destroys the sandbox, so it runs in a job and the merge answers without waiting for it.
     *
     * @param  Collection<int, YakTask>  $tasks
     * @param  Collection<int, ThreadRepository>  $rows
     */
    private function closeThreads(Collection $tasks, Collection $rows, bool $merged, CarbonInterface $closedAt, ?int $mergedByUserId): void
    {
        $sync = app(ThreadPullRequestSync::class);

        foreach ($rows as $row) {
            $sync->recordOutcome($row, $merged, $closedAt, $mergedByUserId);
        }

        $rowThreadIds = $rows->pluck('thread_id');
        $threadIds = $tasks->pluck('thread_id')->merge($rowThreadIds)->filter()->unique();

        Thread::withoutGlobalScopes()->whereIn('id', $threadIds)->pluck('id')->each(function (int $threadId) use ($rowThreadIds, $merged): void {
            $hasRepositoryRows = $rowThreadIds->contains($threadId);

            if ($hasRepositoryRows || $merged) {
                CloseEndedThreadJob::dispatch($threadId, $hasRepositoryRows);
            }
        });
    }
}
