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
    /**
     * The run kind of a co-owner decision or an early warning answer. It names the person and the task, so one
     * person's click never joins the run of another person or of another task of the thread.
     */
    public static function personalKind(string $prefix, string $verb, int $userId, ?int $taskId): string
    {
        return "{$prefix}.{$verb}:u{$userId}:t" . ($taskId ?? 0);
    }

    public function decision(Thread|YakTask $subject, User $user, string $verb, string $action, ?string $feedback = null, ?int $taskId = null): ActionRun
    {
        $run = ActionRuns::startAndDispatch($subject, self::personalKind('co-owner', $verb, $user->id, $this->taskIdOf($subject, $taskId, false)), $user, fn (ActionRun $run) => ApplyThreadCoOwnerDecisionJob::dispatch($run->id, $subject instanceof Thread ? $subject->id : null, $user->id, $action, $feedback, $taskId));

        return $run;
    }

    public function earlyWarning(Thread|YakTask $subject, User $user, string $verb, string $action, ?int $coOwnerUserId = null, ?int $taskId = null): ActionRun
    {
        $run = ActionRuns::startAndDispatch($subject, self::personalKind('early-warning', $verb, $user->id, $this->taskIdOf($subject, $taskId, true)), $user, fn (ActionRun $run) => AnswerThreadEarlyWarningJob::dispatch($run->id, $subject instanceof Thread ? $subject->id : null, $user->id, $action, $coOwnerUserId, $taskId));

        return $run;
    }

    /**
     * A run on another task of the thread than its head carries the task in its kind, so it never joins the run of the
     * head. The head keeps the plain kind: the thread page finds its run, and takes it back, by that kind.
     *
     * @param  string  $kind  the run kind, e.g. `task.retry`
     * @param  string  $action  one of the RunThreadTaskActionJob actions
     */
    public function taskAction(Thread|YakTask $subject, User $user, string $kind, string $action, ?int $taskId = null): ActionRun
    {
        if ($taskId !== null && $subject instanceof Thread && ThreadTasks::head($subject)?->id !== $taskId) {
            $kind .= ":t{$taskId}";
        }

        $run = ActionRuns::startAndDispatch($subject, $kind, $user, fn (ActionRun $run) => RunThreadTaskActionJob::dispatch($run->id, $subject instanceof Thread ? $subject->id : null, $user->id, $action, $taskId));

        return $run;
    }

    /**
     * The task a decision is about: the one named, the task that is the subject itself, or the thread's co-owner task
     * (an early warning comes before any request, so it falls back to the head task).
     */
    private function taskIdOf(Thread|YakTask $subject, ?int $taskId, bool $isEarlyWarning): ?int
    {
        if ($taskId !== null || $subject instanceof YakTask) {
            return $taskId ?? $subject->id;
        }

        return (ThreadTasks::coOwnerTask($subject) ?? ($isEarlyWarning ? ThreadTasks::head($subject) : null))?->id;
    }
}
