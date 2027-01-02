<?php

namespace App\Services\CoOwner;

use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;

/** The Yak user who asked for a task, or null when nobody maps to it. */
class TaskRequester
{
    public function __construct(private SlackUserResolver $slackUsers) {}

    /**
     * A conversation is judged by its original requester, so follow-ups inherit the root's user. A sub-thread that Yak
     * started by itself has no starter, so that it uses nobody's connections: whoever started the main thread asked for it.
     */
    public function for(YakTask $task): ?User
    {
        if ($task->startedBy !== null) {
            return $task->startedBy;
        }

        if ($task->slack_user_id !== null && $task->slack_user_id !== '') {
            return $this->slackUsers->userFor($task->slack_user_id);
        }

        $mainTask = $this->firstTaskOfMainThread($task);

        return $mainTask === null ? null : $this->for($mainTask);
    }

    /** Null for a task that is not in a sub-thread. Read past the visibility scope, as the gate judges private threads too. */
    private function firstTaskOfMainThread(YakTask $task): ?YakTask
    {
        $thread = $task->thread_id === null ? null : Thread::query()->withoutGlobalScopes()->find($task->thread_id);

        if ($thread === null || ! $thread->isChild()) {
            return null;
        }

        return YakTask::query()->withoutGlobalScopes()->where('thread_id', $thread->root_thread_id)->oldest('id')->first();
    }

    /** Who decides for the request now: the requester, or the owner once the requester handed the thread on. */
    public function decider(YakTask $task): ?User
    {
        return $task->standInFor($this->for($task));
    }

    /**
     * Whether a viewer is the root's requester: the user who started it, else
     * the Slack user who asked, else the user the requester maps to. The owner
     * of the thread takes the place of a requester who handed it on.
     */
    public function isRequester(YakTask $root, ?User $user, ?string $slackUserId): bool
    {
        if ($root->startedBy !== null) {
            return $root->standInFor($root->startedBy)?->is($user) === true;
        }

        $requester = $this->for($root);
        $decider = $root->standInFor($requester);

        if ($slackUserId !== null && $slackUserId !== '' && $slackUserId === $root->slack_user_id) {
            return $requester === null || $requester->is($decider);
        }

        return $decider?->is($user) === true;
    }
}
