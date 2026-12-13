<?php

namespace App\Jobs\AfterTurn;

use App\Contracts\SandboxShell;
use App\DataTransferObjects\AgentRunResult;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Services\Telemetry\RunRecorder;
use App\Services\Threads\PullRequests\RepositoryCiRetry;
use App\Services\Threads\PullRequests\ThreadRepositoryPullRequests;
use App\Services\Threads\UnpushedCommits;
use Illuminate\Support\Facades\Log;

/**
 * The work after a turn started for an event on a sibling repo's pull request:
 * publishes the extra repos. The head task has usually succeeded already, so
 * this job runs on a terminal task and never writes its status.
 */
class FinishRepositoryTurnJob extends FinishThreadTurnJob
{
    protected function runsOnTerminalTask(): bool
    {
        return true;
    }

    protected function finishTurn(Repository $repository, AgentRunResult $result, SandboxShell $shell, string $container, RunRecorder $recorder): void
    {
        if ($result->isError) {
            Log::channel('yak')->warning('A repository event turn ended in error; nothing was published', ['task_id' => $this->task->id, 'error' => $result->resultSummary]);

            return;
        }

        app(ThreadRepositoryPullRequests::class)->publishForTask($this->task);
        app(UnpushedCommits::class)->push($this->task->thread()->withoutGlobalScopes()->firstOrFail());
        app(RepositoryCiRetry::class)->afterTurn(TaskRun::query()->findOrFail($this->taskRunId));
    }

    protected function reportFailure(string $message, ?\Throwable $cause = null): void
    {
        Log::channel('yak')->warning('A repository event turn finisher failed', ['task_id' => $this->task->id, 'error' => $message]);
    }
}
