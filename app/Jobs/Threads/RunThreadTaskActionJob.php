<?php

namespace App\Jobs\Threads;

use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Tasks\TaskActions;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadTaskActions;

/**
 * The task actions that read GitHub before they act: Retry (which looks at CI after a timeout) and Request review
 * (which reads the pull request). The run's result carries the sentence the web used to flash and, for a new
 * review, the thread that shows it.
 */
class RunThreadTaskActionJob extends ThreadActionJob
{
    public const RETRY = 'retry';

    public const REQUEST_REVIEW = 'request-review';

    /** Retry of one task of the thread (the app's task routes), where RETRY retries the head task. */
    public const RETRY_TASK = 'retry-task';

    public const RERUN_REVIEW = 'rerun-review';

    public function __construct(int $actionRunId, public readonly ?int $threadId, public readonly int $userId, public readonly string $action, public readonly ?int $taskId = null)
    {
        parent::__construct($actionRunId);
    }

    protected function failureMessage(): string
    {
        return match ($this->action) {
            self::RETRY, self::RETRY_TASK => 'Yak could not retry. Try again in a moment.',
            self::RERUN_REVIEW => 'Yak could not re-run the review. Try again in a moment.',
            default => 'Yak could not request the review. Try again in a moment.',
        };
    }

    protected function perform(ActionRun $run): void
    {
        if ($this->action === self::RETRY_TASK || $this->action === self::RERUN_REVIEW) {
            $this->performOnTask($run);

            return;
        }

        $thread = Thread::query()->withoutGlobalScopes()->findOrFail($this->threadId);
        $actions = app(ThreadTaskActions::class);

        if ($this->action === self::RETRY) {
            $run->heartbeat('Checking the pull request on GitHub');

            // A cancel that won the race for the row ended the run: nothing is retried.
            if ($run->status !== 'pending') {
                return;
            }

            $run->succeed(['sentence' => $actions->retry($thread, User::query()->findOrFail($this->userId))->sentence]);

            return;
        }

        $run->heartbeat('Reading the pull request on GitHub');

        if ($run->status !== 'pending') {
            return;
        }

        $outcome = $actions->requestReview($thread);
        $reviewThread = $outcome->isNewReview ? $outcome->task->thread : null;
        $user = User::query()->find($this->userId);
        $target = $reviewThread !== null && app(ThreadAccess::class)->canSee($user, $reviewThread) ? $reviewThread : null;

        if ($outcome->isError) {
            $run->fail($outcome->sentence);

            return;
        }

        $run->succeed(['sentence' => $outcome->sentence, 'threadId' => $target?->public_id]);
    }

    private function performOnTask(ActionRun $run): void
    {
        $task = YakTask::query()->withoutGlobalScopes()->findOrFail($this->taskId);
        $taskActions = app(TaskActions::class);

        $run->heartbeat('Reading the pull request on GitHub');

        if ($run->status !== 'pending') {
            return;
        }

        $outcome = $this->action === self::RETRY_TASK ? $taskActions->retry($task) : $taskActions->rerunReview($task);

        $run->succeed(['sentence' => $outcome->sentence, 'status' => $outcome->status]);
    }
}
