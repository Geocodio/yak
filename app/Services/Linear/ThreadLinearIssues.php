<?php

namespace App\Services\Linear;

use App\DataTransferObjects\LinearIssueSnapshot;
use App\Jobs\Projects\FollowLinearProjectJob;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Database\Eloquent\Collection;

/**
 * The Linear tickets of a thread family. Rows hang on the root thread.
 */
class ThreadLinearIssues
{
    /**
     * @return Collection<int, ThreadLinearIssue>
     */
    public function forThread(Thread $thread): Collection
    {
        return ThreadLinearIssue::query()->where('thread_id', $thread->rootThread()->id)->orderBy('id')->get();
    }

    /**
     * @return Collection<int, ThreadLinearIssue>
     */
    public function forTask(YakTask $task): Collection
    {
        $thread = $task->thread_id === null ? null : Thread::query()->withoutGlobalScopes()->find($task->thread_id);

        return $thread === null ? new Collection : $this->forThread($thread);
    }

    /**
     * Links the ticket to the thread's root. Linking the same ticket again keeps the existing row.
     *
     * @param  'started_thread'|'linked'|'created'  $origin
     * @param  array<string, mixed>  $extraAttributes  Set on the row only when it is created
     * @param  bool  $isNew  false for a ticket that the thread had all along, which never moves the thread to its project
     */
    public function link(Thread $thread, LinearIssueSnapshot $issue, string $origin, ?User $by, ?string $agentSessionId = null, array $extraAttributes = [], bool $isNew = true): ThreadLinearIssue
    {
        $row = ThreadLinearIssue::query()->firstOrCreate(
            ['thread_id' => $thread->rootThread()->id, 'linear_issue_id' => $issue->id],
            [
                'identifier' => $issue->identifier,
                'title' => $issue->title,
                'url' => $issue->url,
                'team_id' => $issue->teamId,
                'state_name' => $issue->stateName,
                'state_type' => $issue->stateType,
                'assignee_name' => $issue->assigneeName,
                'assignee_email' => $issue->assigneeEmail,
                'agent_session_id' => $agentSessionId,
                'origin' => $origin,
                'linked_by_user_id' => $by?->id,
                'refreshed_at' => now(),
                ...$isNew ? ['is_project_unread' => true] : [],
                ...$extraAttributes,
            ],
        );

        // The project of the newest ticket is the project of the thread. A queue that is down never loses the ticket:
        // the regular look at Linear finds the row unread.
        if ($isNew && $row->wasRecentlyCreated) {
            // The job goes to the queue when the pending dispatch is gone, which must happen inside the closure.
            rescue(function () use ($row): void {
                FollowLinearProjectJob::dispatch($row->id)->afterCommit();
            });
        }

        return $row;
    }

    public function unlink(ThreadLinearIssue $row): void
    {
        $row->delete();
    }
}
