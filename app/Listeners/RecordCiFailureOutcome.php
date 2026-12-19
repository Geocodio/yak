<?php

namespace App\Listeners;

use App\Channels\GitHub\AppService;
use App\Enums\TaskStatus;
use App\Events\TaskStatusChanged;
use App\Models\CiFailureClaim;
use App\Models\CiJobFailure;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\CiFailure\CiFailureNotificationGate;
use App\Services\CiFailure\CiFailureOutcome;
use App\Services\CiFailure\CiFailureTaskCreator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Turns the end of a ci-failure task into claim state: the outcome, the
 * retry backoff, and what later failures should be suppressed by.
 */
class RecordCiFailureOutcome
{
    public function handle(TaskStatusChanged $event): void
    {
        $task = $event->task;

        if ($task->source !== CiFailureTaskCreator::SOURCE
            || ! in_array($event->to, [TaskStatus::Success, TaskStatus::Failed, TaskStatus::Cancelled, TaskStatus::Expired], true)) {
            return;
        }

        $transitionKey = "ci-failure-outcome:{$task->id}:{$event->to->value}:" . ($task->completed_at?->getTimestamp() ?? 0);

        if (! Cache::add($transitionKey, true, now()->addDay())) {
            return;
        }

        $claims = CiFailureClaim::query()->where('yak_task_id', $task->id)->get();

        if ($claims->isEmpty()) {
            return;
        }

        $summary = $task->result_summary;
        $isFailed = $event->to === TaskStatus::Failed;
        $isStopped = in_array($event->to, [TaskStatus::Cancelled, TaskStatus::Expired], true);
        $outcome = match (true) {
            $isStopped => CiFailureOutcome::Cancelled,
            $isFailed && ! CiFailureOutcome::hasLine($summary) => CiFailureOutcome::Infrastructure,
            default => CiFailureOutcome::fromSummary($summary),
        };

        // A fix that never became a pull request fixed nothing.
        if ($event->to === TaskStatus::Success
            && $task->pr_url === null
            && in_array($outcome, [CiFailureOutcome::Fixed, CiFailureOutcome::UnverifiedFix], true)) {
            $outcome = CiFailureOutcome::CannotFix;
        }

        $backsOff = $isFailed || $isStopped || $outcome === CiFailureOutcome::CannotFix;
        $shouldNotify = false;

        foreach ($claims as $claim) {
            $shouldNotify = $shouldNotify
                || (! in_array($outcome, [CiFailureOutcome::Infrastructure, CiFailureOutcome::Cancelled], true) && $claim->last_outcome !== $outcome->value);

            if ($backsOff) {
                $claim->recordFailedAttempt($outcome->value);
            } else {
                // A definite answer replaces the backoff an earlier, interrupted attempt of this task left behind.
                $claim->update(['last_outcome' => $outcome->value, 'blocked_until' => null]);
            }
        }

        if ($isFailed || ! in_array($outcome, [CiFailureOutcome::Fixed, CiFailureOutcome::UnverifiedFix], true)) {
            CiFailureNotificationGate::remember($task, $shouldNotify);
        } else {
            CiFailureNotificationGate::forget($task);
        }

        match ($outcome) {
            CiFailureOutcome::AlreadyFixed => $this->recordDefaultBranchHead($task),
            CiFailureOutcome::NotShared => $this->resolveEvidence($task),
            CiFailureOutcome::CoveredByPullRequest => $this->recordCoveringPullRequest($task, $summary),
            default => null,
        };
    }

    private function recordDefaultBranchHead(YakTask $task): void
    {
        $repository = Repository::query()->where('slug', $task->repo)->first();

        if ($repository === null) {
            return;
        }

        try {
            $sha = app(AppService::class)->getBranchHeadSha(
                (int) config('yak.channels.github.installation_id'),
                $repository->github_full_name,
                $repository->default_branch,
            );
        } catch (Throwable $exception) {
            report($exception);
            $sha = null;
        }

        if ($sha === null) {
            Log::channel('yak')->warning('Could not read the default branch head for an already_fixed ci-failure task', ['task_id' => $task->id]);

            return;
        }

        CiFailureClaim::query()->where('yak_task_id', $task->id)->update(['fix_merge_sha' => $sha]);
    }

    private function resolveEvidence(YakTask $task): void
    {
        $context = json_decode((string) $task->context, true);
        $jobUrls = array_values(array_filter(array_column((array) ($context['failures'] ?? []), 'job_url')));

        CiJobFailure::query()
            ->where('repo', $task->repo)
            ->whereIn('job_url', $jobUrls)
            ->whereNull('resolved_at')
            ->update(['resolved_at' => now(), 'resolution' => 'not_shared']);
    }

    private function recordCoveringPullRequest(YakTask $task, ?string $summary): void
    {
        $number = CiFailureOutcome::coveredPullRequestNumber($summary);
        $repository = Repository::query()->where('slug', $task->repo)->first();

        if ($number === null || $repository === null) {
            return;
        }

        CiFailureClaim::query()->where('yak_task_id', $task->id)
            ->update(['skipped_pr_url' => "https://github.com/{$repository->github_full_name}/pull/{$number}"]);
    }
}
