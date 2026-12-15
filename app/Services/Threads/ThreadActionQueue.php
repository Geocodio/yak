<?php

namespace App\Services\Threads;

use App\Jobs\Threads\AnswerThreadEarlyWarningJob;
use App\Jobs\Threads\ApplyThreadCoOwnerDecisionJob;
use App\Jobs\Threads\RunThreadTaskActionJob;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Remote\ActionRuns;

/**
 * Starts the background run of a thread action and queues its job, once: a repeat while the run is pending returns
 * that run and queues nothing. A task that has no thread is the run's subject itself. The web and the app routes share it, so no route waits on GitHub or Slack.
 */
class ThreadActionQueue
{
    public function decision(Thread|YakTask $subject, User $user, string $verb, string $action, ?string $feedback = null, ?int $taskId = null): ActionRun
    {
        $run = ActionRuns::start($subject, "co-owner.{$verb}", $user);

        if ($run->wasRecentlyCreated) {
            ApplyThreadCoOwnerDecisionJob::dispatch($run->id, $subject instanceof Thread ? $subject->id : null, $user->id, $action, $feedback, $taskId);
        }

        return $run;
    }

    public function earlyWarning(Thread|YakTask $subject, User $user, string $verb, string $action, ?int $coOwnerUserId = null, ?int $taskId = null): ActionRun
    {
        $run = ActionRuns::start($subject, "early-warning.{$verb}", $user);

        if ($run->wasRecentlyCreated) {
            AnswerThreadEarlyWarningJob::dispatch($run->id, $subject instanceof Thread ? $subject->id : null, $user->id, $action, $coOwnerUserId, $taskId);
        }

        return $run;
    }

    /**
     * @param  string  $kind  the run kind, e.g. `task.retry`
     * @param  string  $action  one of the RunThreadTaskActionJob actions
     */
    public function taskAction(Thread|YakTask $subject, User $user, string $kind, string $action, ?int $taskId = null): ActionRun
    {
        $run = ActionRuns::start($subject, $kind, $user);

        if ($run->wasRecentlyCreated) {
            RunThreadTaskActionJob::dispatch($run->id, $subject instanceof Thread ? $subject->id : null, $user->id, $action, $taskId);
        }

        return $run;
    }
}
