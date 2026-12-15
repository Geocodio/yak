<?php

namespace App\Jobs\Threads;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Exceptions\ThreadActionRefused;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\Thread;
use App\Services\Threads\ThreadCiChecks;
use App\Services\Threads\ThreadTasks;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * "Re-run failed checks": asks GitHub to run the failed jobs of the branch's newest commit again, then reads the checks.
 */
class RerunThreadCiChecksJob extends ThreadActionJob
{
    public function __construct(int $actionRunId, public readonly int $threadId)
    {
        parent::__construct($actionRunId);
    }

    protected function failureMessage(): string
    {
        return 'GitHub could not be reached. Try again in a moment.';
    }

    protected function perform(ActionRun $run): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->findOrFail($this->threadId);
        $task = ThreadTasks::head($thread);
        $installationId = (int) config('yak.channels.github.installation_id');

        if (! $thread->isOpen() || $task?->branch_name === null || $installationId === 0) {
            throw self::refused('This thread has no checks to re-run.');
        }

        $run->heartbeat('Asking GitHub to re-run the failed checks');
        $gitHub = app(GitHubAppService::class);
        $slug = Repository::githubNameFor($task->repo);

        try {
            $failedRuns = array_filter(
                $gitHub->latestCommitWorkflowRunsForBranch($installationId, $slug, $task->branch_name, isTimeBounded: true),
                fn (array $workflowRun): bool => ! GitHubAppService::isUnfinishedWorkflowRun($workflowRun)
                    && ! in_array($workflowRun['conclusion'], ['success', 'skipped', 'neutral'], true),
            );

            if ($failedRuns === []) {
                throw self::refused('There are no failed checks to re-run.');
            }

            foreach ($failedRuns as $workflowRun) {
                $response = $gitHub->rerunFailedJobsResponse($installationId, $slug, $workflowRun['id'], isTimeBounded: true);

                if (! $response->successful()) {
                    throw self::refused('GitHub did not accept the re-run. The failed run is unchanged.');
                }
            }
        } catch (ThreadActionRefused $refused) {
            throw $refused;
        } catch (Throwable $unreachable) {
            Log::channel('yak')->warning('Could not re-run the failed checks of a thread', ['thread_id' => $thread->id, 'error' => $unreachable->getMessage()]);

            throw self::refused('GitHub did not answer. The failed run is unchanged.');
        }

        ThreadCiChecks::sync($thread);
    }

    private static function refused(string $message): ThreadActionRefused
    {
        return new ThreadActionRefused('ci_rerun_refused', $message, [], 422);
    }
}
