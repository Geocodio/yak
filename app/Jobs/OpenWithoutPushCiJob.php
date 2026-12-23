<?php

namespace App\Jobs;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Enums\TaskStatus;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\PushWorkflows;
use App\Services\TaskLogger;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Runs right after the push of a task that waits on GitHub Actions for a branch without a pull request. When no workflow can
 * start on a push to that branch, nothing will ever report, so the pull request opens at once. In every other case
 * {@see CheckCiStartedJob} decides after its wait.
 */
class OpenWithoutPushCiJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 60;

    public int $tries = 3;

    public function __construct(public readonly YakTask $task)
    {
        $this->onQueue('default');
    }

    public function handle(GitHubAppService $github, PushWorkflows $workflows): void
    {
        $task = $this->task->fresh();
        $installationId = (int) config('yak.channels.github.installation_id');
        $repository = $task === null ? null : Repository::where('slug', $task->repo)->first();

        // A pull request's own workflows start on a push to its branch.
        if ($task === null
            || $task->status !== TaskStatus::AwaitingCi
            || $task->waiting_on_default_branch_at !== null
            || $task->branch_name === null
            || $task->pr_url !== null
            || $repository === null
            || $repository->settings()->ciSystem() !== 'github_actions'
            || $installationId === 0) {
            return;
        }

        try {
            $headSha = $github->findBranchHeadSha($installationId, $repository->github_full_name, $task->branch_name);

            // GitHub can take a moment to show a branch that was just pushed.
            if ($headSha === null) {
                if ($this->attempts() < $this->tries) {
                    $this->release(10);
                }

                return;
            }

            if ($github->findOpenPullRequestForBranchOrFail($installationId, $repository->github_full_name, $task->branch_name) !== null
                || $workflows->mayStart($repository, $task->branch_name, $headSha)
                || $github->commitHasCiActivity($installationId, $repository->github_full_name, $headSha)) {
                return;
            }
        } catch (\Throwable $e) {
            TaskLogger::warning($task, 'Could not read whether a push starts CI', ['error' => $e->getMessage()]);

            return;
        }

        TaskLogger::info($task, CheckCiStartedJob::NO_CI_LOG_MESSAGE, ['head_sha' => $headSha]);

        ProcessCIResultJob::dispatch($task, passed: true, commitSha: $headSha);
    }
}
