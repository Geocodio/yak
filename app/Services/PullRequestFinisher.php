<?php

namespace App\Services;

use App\Channels\GitHub\GitHubIssue;
use App\Enums\NotificationType;
use App\Enums\TaskStatus;
use App\Jobs\SendNotificationJob;
use App\Models\YakTask;
use App\Services\Linear\LinearIssueSync;

/**
 * What happens once a task's pull request is open: the task succeeds, Linear
 * hears about it, and the requester gets the PR link.
 */
class PullRequestFinisher
{
    public function finish(YakTask $task, ?string $messagePrefix = null): void
    {
        $prUrl = $task->pr_url ?? '';

        TaskLogger::info($task, 'PR created', ['pr_url' => $prUrl]);

        $task->update([
            'status' => TaskStatus::Success,
            'completed_at' => now(),
        ]);

        app(LinearIssueSync::class)->pullRequestOpened($task, $prUrl);

        // The result is queued after the Linear action above, so Linear's
        // last activity is the `response` that completes the session.
        $this->notifyUnlessGitHubStarted($task, NotificationType::Result, "{$messagePrefix}PR created: {$prUrl}");

        TaskLogger::info($task, 'Task completed');
    }

    /**
     * Work that started on a pull request already has its comment there from
     * CreatePullRequestJob, and GitHub notifies the people on that pull
     * request. A second comment for the same event would notify them twice.
     * Work asked for on an issue has no comment there yet.
     */
    public function notifyUnlessGitHubStarted(YakTask $task, NotificationType $type, string $message): void
    {
        if ($task->source === 'github' && GitHubIssue::answeredOn($task) === null) {
            return;
        }

        SendNotificationJob::dispatch($task, $type, $message);
    }
}
