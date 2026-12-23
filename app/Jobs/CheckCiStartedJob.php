<?php

namespace App\Jobs;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Console\Commands\TimeoutAwaitingCiCommand;
use App\Enums\TaskStatus;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\TaskLogger;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Runs a few minutes after a task starts waiting on GitHub Actions. When GitHub
 * shows no CI of any kind for the branch's head commit, nothing will ever report,
 * so the pull request opens now instead of after the CI timeout.
 */
class CheckCiStartedJob implements ShouldQueue
{
    use Queueable;

    public const NO_CI_LOG_MESSAGE = 'No CI started for this commit, opening the pull request';

    public int $timeout = 30;

    public function __construct(public readonly YakTask $task)
    {
        $this->onQueue('default');
    }

    public static function dispatchIfGitHubActions(YakTask $task): void
    {
        $repository = Repository::where('slug', $task->repo)->first();

        if ($repository?->settings()->ciSystem() === 'github_actions') {
            OpenWithoutPushCiJob::dispatch($task);
            self::dispatch($task)->delay(now()->addSeconds((int) config('yak.ci_start_grace_seconds', 180)));
        }
    }

    public function handle(GitHubAppService $github): void
    {
        $task = $this->task->fresh();
        $installationId = (int) config('yak.channels.github.installation_id');
        $repository = $task === null ? null : Repository::where('slug', $task->repo)->first();

        if ($task === null
            || $task->status !== TaskStatus::AwaitingCi
            || $task->waiting_on_default_branch_at !== null
            || $task->branch_name === null
            || $repository === null
            || $installationId === 0
            || $task->logs()->whereIn('message', TimeoutAwaitingCiCommand::CI_REPORT_MESSAGES)->exists()) {
            return;
        }

        try {
            $headSha = $github->findBranchHeadSha($installationId, $repository->github_full_name, $task->branch_name);

            if ($headSha === null || $github->commitHasCiActivity($installationId, $repository->github_full_name, $headSha)) {
                return;
            }
        } catch (\Throwable $e) {
            // The CI timeout still covers a task whose commit GitHub could not be asked about.
            TaskLogger::warning($task, 'Could not ask GitHub whether CI started', ['error' => $e->getMessage()]);

            return;
        }

        TaskLogger::info($task, self::NO_CI_LOG_MESSAGE, ['head_sha' => $headSha]);

        ProcessCIResultJob::dispatch($task, passed: true, commitSha: $headSha);
    }
}
