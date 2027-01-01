<?php

namespace App\Jobs\Concerns;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Contracts\SandboxShell;
use App\DataTransferObjects\AgentRunResult;
use App\DataTransferObjects\TaskStop;
use App\Enums\NotificationType;
use App\Enums\TaskStatus;
use App\GitOperations;
use App\Jobs\FlushSteeringMessagesJob;
use App\Jobs\OpenWithoutPushCiJob;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\SendNotificationJob;
use App\Models\DailyCost;
use App\Models\Repository;
use App\Services\ArtifactPersister;
use App\Services\DefaultBranchCi;
use App\Services\IncusSandboxManager;
use App\Services\SandboxArtifactCollector;
use App\Services\TaskLogger;
use App\Services\TaskMetricsAccumulator;
use App\Services\Telemetry\RunRecorder;
use App\Services\Threads\PullRequests\ThreadRepositoryPullRequests;
use App\Services\YakPersonality;
use Illuminate\Support\Facades\Log;
use Throwable;

trait FinishesRetryRuns
{
    use CompletesTeleportTurns;
    use EndsHeldTurns;
    use KnowsPushedTurns;
    use ResumesAgentOnExistingBranch;

    private function finishRetryResult(Repository $repository, AgentRunResult $result, SandboxShell $sandbox, string $containerName, RunRecorder $recorder): void
    {
        if ($result->isError) {
            TaskMetricsAccumulator::record($this->task, $result);
            $this->handleError($result->failureMessage(), stop: $result->stop());

            return;
        }

        if ($result->wrongRepository && $this->handleWrongRepository($repository, $result, countsAsNewTask: false)) {
            return;
        }

        SandboxArtifactCollector::exclusive($this->task, function () use ($sandbox, $containerName): void {
            SandboxArtifactCollector::collect($sandbox, $containerName, $this->task);
            ArtifactPersister::persist($this->task);
        });

        $this->handleSuccess($repository, $result, $sandbox, $containerName, $recorder);
    }

    private function handleSuccess(Repository $repository, AgentRunResult $result, SandboxShell $sandbox, string $containerName, RunRecorder $recorder): void
    {
        TaskMetricsAccumulator::record($this->task, $result);
        $this->task->update(['ci_diagnosis' => $result->ciDiagnosis]);
        // The task was counted the day its first run finished.
        DailyCost::accumulate($result->costUsd, newTask: false);

        if ($this->isUnpublishedTeleportTask()) {
            $this->completeTeleportTurn($result, $recorder);

            return;
        }

        $workspacePath = IncusSandboxManager::workspacePath();

        if ($this->task->branch_name !== null) {
            // Safety check
            $branchResult = $sandbox->run($containerName, "cd {$workspacePath} && git rev-parse --abbrev-ref HEAD", timeout: 10);
            $currentBranch = trim($branchResult->output());

            if ($currentBranch === $repository->default_branch) {
                throw new \RuntimeException("Sandbox is on the default branch '{$currentBranch}'. Refusing to push.");
            }

            $hasCommits = GitOperations::hasNewCommits($sandbox, $containerName, $workspacePath, $repository->default_branch);

            if (! $hasCommits) {
                app(ThreadRepositoryPullRequests::class)->publishForTask($this->task);

                if (GitOperations::hasUncommittedChanges($sandbox, $containerName, $workspacePath)) {
                    throw new \RuntimeException(
                        'Agent finished retry with uncommitted changes -- run `git add -A && git commit` before returning.'
                    );
                }

                $recorder->noChanges();
                $this->finishWithoutChanges($result, 'Answered without code changes (retry)');

                return;
            }

            if ($this->endsHeld($result->resultSummary)) {
                return;
            }

            if ($repository->settings()->ciSystem() !== 'none' && ! $this->branchDiffersFromRemote($sandbox, $containerName, $workspacePath) && ! $this->isCommitOfTurnPushed($sandbox, $containerName)) {
                $this->rerunCiOnUnchangedBranch($repository, $result);

                return;
            }

            // Counted against the branch as it was fetched; the rebase above
            // rewrites hashes, so the commit count can include replayed ones.
            $recorder->gitStats(GitOperations::changeStats($sandbox, $containerName, $workspacePath, "origin/{$this->task->branch_name}"));

            $this->task->update($this->postAgentUpdate($repository, $result));

            // The retry overwrites the previous attempt, except on a branch that existed before the thread.
            $this->pushExistingBranch($sandbox, $containerName, $repository, $this->task->branch_name);

            app(ThreadRepositoryPullRequests::class)->publishForTask($this->task);

            $recorder->mark('post_agent');

            TaskLogger::info($this->task, 'Change pushed -- retry', ['branch' => $this->task->branch_name]);

            if ($this->task->pr_url !== null) {
                FlushSteeringMessagesJob::dispatchIfQueued($this->task);
            }
        } else {
            $this->task->update($this->postAgentUpdate($repository, $result));
        }

        if ($repository->settings()->ciSystem() === 'none') {
            ProcessCIResultJob::dispatch($this->task, passed: true)->afterCommit();
        } else {
            OpenWithoutPushCiJob::dispatch($this->task)->afterCommit();
            $message = YakPersonality::generate(NotificationType::Progress, "Pushed retry on branch {$this->task->branch_name} -- waiting for CI to finish before opening a PR.");
            SendNotificationJob::dispatch($this->task, NotificationType::Progress, $message);
        }
    }

    private function finishWithoutChanges(AgentRunResult $result, string $logMessage): void
    {
        $this->task->update([
            'status' => TaskStatus::Success,
            'completed_at' => now(),
            'result_summary' => $result->resultSummary,
            'pr_body_update' => null,
            'model_used' => config('yak.default_model'),
        ]);

        TaskLogger::info($this->task, $logMessage, ['branch' => $this->task->branch_name]);

        $message = YakPersonality::generate(NotificationType::Result, $result->resultSummary);
        SendNotificationJob::dispatch($this->task, NotificationType::Result, $message);
    }

    private function branchDiffersFromRemote(SandboxShell $sandbox, string $containerName, string $workspacePath): bool
    {
        $diff = $sandbox->run($containerName, "cd {$workspacePath} && git rev-list --count origin/{$this->task->branch_name}...HEAD", timeout: 15);

        return $diff->exitCode() !== 0 || (int) trim($diff->output()) > 0;
    }

    /**
     * The agent left the branch as CI last saw it, so a push starts no new CI
     * run. The failed GitHub Actions jobs on that commit run again instead, and
     * the task fails now when they cannot, so it never waits on a CI result
     * that is not coming.
     */
    private function rerunCiOnUnchangedBranch(Repository $repository, AgentRunResult $result): void
    {
        // A failure the default branch shares is not this branch's to fix, and a rerun would fail the same way.
        if (app(DefaultBranchCi::class)->failingChecksAlsoFailOnDefaultBranch($this->task, $repository)) {
            $this->finishWithoutChanges($result, 'No new changes and all failing CI also fails on the default branch -- finished without a CI rerun');

            return;
        }

        $isGreen = $this->hasOnlyPassingCiRuns($repository);

        // CI results of an ended pull request are ignored, so nothing would finish the task later.
        if ($isGreen && $this->task->pr_url !== null && ! $this->task->prIsOpen()) {
            $this->finishWithoutChanges($result, 'No new changes, CI already passed and the pull request has ended');

            return;
        }

        $this->task->update($this->postAgentUpdate($repository, $result));

        // A branch whose newest commit already passed CI goes on as passed:
        // no CI event is coming for an unchanged head.
        if ($isGreen) {
            $this->task->update(['pushed_nothing' => $this->task->pr_url !== null]);
            TaskLogger::info($this->task, 'No new changes and CI already passed', ['branch' => $this->task->branch_name]);
            ProcessCIResultJob::dispatch($this->task, passed: true)->afterCommit();

            return;
        }

        if (! $this->rerunFailedCiJobs($repository)) {
            $this->handleError('Retry made no changes to the branch, so CI could not run again on it.');

            return;
        }

        TaskLogger::info($this->task, 'No new changes -- rerunning failed CI jobs', ['branch' => $this->task->branch_name]);

        $message = YakPersonality::generate(NotificationType::Progress, "Retry made no changes on {$this->task->branch_name} -- rerunning the failed CI jobs before opening a PR.");
        SendNotificationJob::dispatch($this->task, NotificationType::Progress, $message);
    }

    private function hasOnlyPassingCiRuns(Repository $repository): bool
    {
        $installationId = (int) config('yak.channels.github.installation_id');

        if ($repository->settings()->ciSystem() !== 'github_actions' || $installationId === 0) {
            return false;
        }

        try {
            $runs = app(GitHubAppService::class)->latestCommitWorkflowRunsForBranch($installationId, $repository->github_full_name, (string) $this->task->branch_name);
        } catch (Throwable) {
            return false;
        }

        return $runs !== [] && array_filter(
            $runs,
            fn (array $run): bool => GitHubAppService::isUnfinishedWorkflowRun($run) || ! in_array($run['conclusion'], ['success', 'skipped', 'neutral'], true),
        ) === [];
    }

    private function rerunFailedCiJobs(Repository $repository): bool
    {
        $installationId = (int) config('yak.channels.github.installation_id');

        if ($repository->settings()->ciSystem() !== 'github_actions' || $installationId === 0) {
            return false;
        }

        $gitHub = app(GitHubAppService::class);

        try {
            $failedRuns = array_filter(
                $gitHub->latestCommitWorkflowRunsForBranch($installationId, $repository->github_full_name, (string) $this->task->branch_name),
                fn (array $run): bool => ! GitHubAppService::isUnfinishedWorkflowRun($run)
                    && ! in_array($run['conclusion'], ['success', 'skipped', 'neutral'], true),
            );

            if ($failedRuns === []) {
                return false;
            }

            foreach ($failedRuns as $run) {
                $response = $gitHub->rerunFailedJobsResponse($installationId, $repository->github_full_name, $run['id']);

                if (! $response->successful()) {
                    Log::channel('yak')->warning('GitHub refused to rerun failed CI jobs after an unchanged retry', [
                        'task_id' => $this->task->id,
                        'run_id' => $run['id'],
                        'status' => $response->status(),
                        'message' => $response->json('message') ?? mb_substr($response->body(), 0, 300),
                    ]);

                    return false;
                }
            }

            return true;
        } catch (Throwable $e) {
            Log::channel('yak')->warning('Could not rerun failed CI jobs after an unchanged retry', ['task_id' => $this->task->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function postAgentUpdate(Repository $repository, AgentRunResult $result): array
    {
        $update = [
            'result_summary' => $result->resultSummary,
            // A retry replaces the failed attempt's rewritten description
            // wholesale, so any pr_body_update it left behind must not
            // survive to be published by
            // CreatePullRequestJob::refreshOwnedSections() on this retry's
            // green CI. review_replies survives: the retry keeps the
            // follow-up's commits and only rebases, so the replies still
            // answer the reviewer's comments correctly.
            'pr_body_update' => null,
            'pushed_nothing' => false,
            'model_used' => config('yak.default_model'),
        ];

        if ($repository->settings()->ciSystem() !== 'none') {
            $update['status'] = TaskStatus::AwaitingCi;
        }

        return $update;
    }

    private function handleError(string $errorMessage, ?TaskStop $stop = null): void
    {
        // Don't overwrite a task that's already terminal -- see
        // RunYakJob::handleError() for the full reasoning.
        if ($this->taskIsTerminal($this->task->fresh())) {
            return;
        }

        $this->task->update([
            'status' => TaskStatus::Failed,
            'error_log' => $errorMessage,
            'completed_at' => now(),
        ]);

        TaskLogger::log($this->task, 'Task failed', TaskStop::failureLogLevel($stop), ['error' => $errorMessage]);

        $this->notifySourceOfFailure($errorMessage, $stop);
    }
}
