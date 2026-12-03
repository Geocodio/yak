<?php

namespace App\Services;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Models\Repository;
use App\Models\YakTask;
use Illuminate\Support\Facades\Log;

/**
 * Makes the person responsible for a task, else its author, the assignee of
 * the task's pull request when they have a linked GitHub login.
 */
class ResponsibleAssignee
{
    public function __construct(private readonly GitHubAppService $gitHub) {}

    public function assign(YakTask $task, Repository $repository, int $installationId, int $prNumber): void
    {
        $login = ($task->responsibleUser ?? $task->author)?->github_login;

        if ($login === null || $login === '') {
            return;
        }

        if (! $this->gitHub->assignIfAllowed($installationId, $repository->github_full_name, $prNumber, $login)) {
            Log::channel('yak')->info('ResponsibleAssignee: GitHub does not accept this person as assignee', ['task_id' => $task->id, 'login' => $login]);
        }
    }
}
