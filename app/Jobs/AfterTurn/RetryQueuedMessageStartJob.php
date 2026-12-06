<?php

namespace App\Jobs\AfterTurn;

use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\Threads\QueuedMessageRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Starts the next waiting request again, after the first start met a lock that did not free up in time. With a thread
id it asks the thread for its next request (or `$requestId`); otherwise it repeats the start after the run's turn.
 */
class RetryQueuedMessageStartJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $taskRunId, public readonly int $attempt, public readonly bool $startAfterAnyTurn = false, public readonly ?int $threadId = null, public readonly ?int $requestId = null)
    {
        $this->onQueue('yak-claude');
    }

    public function handle(QueuedMessageRunner $runner): void
    {
        if ($this->threadId !== null) {
            $thread = Thread::query()->find($this->threadId);

            if ($thread !== null) {
                $runner->startNext($thread, ignoresPause: $this->startAfterAnyTurn, requestId: $this->requestId, attempt: $this->attempt);
            }

            return;
        }

        $run = TaskRun::query()->find($this->taskRunId);

        if ($run !== null) {
            $runner->afterTurn($run, $this->attempt, $this->startAfterAnyTurn);
        }
    }
}
