<?php

namespace App\Jobs\Concerns;

use App\Enums\TaskStatus;
use App\Events\TaskStatusChanged;
use App\Models\YakTask;
use App\Services\Threads\ThreadPageRevision;
use Illuminate\Support\Facades\DB;

/**
 * Puts a claimed task back to Pending, so that a later try of the same job claims it again.
 */
trait ReturnsTaskToQueue
{
    /**
     * Call it after the sandbox is destroyed: without a host the task holds no place on a server.
     * False when this claim of the task is over, such as after a person cancelled it, or when a newer try runs it.
     * Then nothing changes. A wait gives its attempt back, so a person sees no retries that never ran.
     */
    private function returnToQueue(int $delaySeconds, bool $isAttempt = false): bool
    {
        // One conditional update, so a cancel at the same moment is never overwritten.
        $isReturned = YakTask::query()
            ->whereKey($this->task->id)
            ->where('status', TaskStatus::Running)
            ->where('started_at', $this->task->started_at)
            // yak:reap-lost-pending finds a task whose job is lost only when it has no start.
            ->update(['status' => TaskStatus::Pending, 'sandbox_host' => null, 'started_at' => null, ...($isAttempt ? [] : ['attempts' => DB::raw('attempts - 1')])]) === 1;

        if (! $isReturned) {
            return false;
        }

        $this->task->refresh();
        TaskStatusChanged::dispatch($this->task, TaskStatus::Running, TaskStatus::Pending);
        ThreadPageRevision::bumpForPullRequest($this->task->pr_url);
        $this->release($delaySeconds);

        return true;
    }
}
