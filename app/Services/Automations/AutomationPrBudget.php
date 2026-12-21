<?php

namespace App\Services\Automations;

use App\Enums\TaskMode;
use App\Enums\ThreadStatus;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;

/**
 * How many pull requests all automations together may have open in one repository. The repository sets the number
 * (`repositories.automation_pr_budget`, 0 means none). What counts: open pull requests of threads that a run started,
 * and open fix threads that a run started and that have not opened a pull request yet, so a burst of threads cannot overshoot.
 */
class AutomationPrBudget
{
    public const int DEFAULT = 5;

    public function budget(string $repository): int
    {
        return (int) (Repository::query()->where('slug', $repository)->value('automation_pr_budget') ?? self::DEFAULT);
    }

    public function used(string $repository): int
    {
        $startedThreads = Thread::query()->withoutGlobalScopes()->whereNotNull('started_by_run_id');

        $openPullRequests = ThreadRepository::query()
            ->where('repo', $repository)
            ->where('pull_request_state', 'open')
            ->whereIn('thread_id', (clone $startedThreads)->select('id'))
            ->distinct()
            ->count('pull_request_url');

        $fixesWithoutPullRequest = (clone $startedThreads)
            ->where('repo', $repository)
            ->where('status', ThreadStatus::Open)
            ->whereIn('id', YakTask::query()->withoutGlobalScopes()->where('mode', TaskMode::Fix->value)->select('thread_id'))
            ->whereNotIn('id', ThreadRepository::query()->whereNotNull('pull_request_url')->select('thread_id'))
            ->count();

        return $openPullRequests + $fixesWithoutPullRequest;
    }
}
