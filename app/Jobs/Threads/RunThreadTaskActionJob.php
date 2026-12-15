<?php

namespace App\Jobs\Threads;

use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\User;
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

    public function __construct(int $actionRunId, public readonly int $threadId, public readonly int $userId, public readonly string $action)
    {
        parent::__construct($actionRunId);
    }

    protected function failureMessage(): string
    {
        return $this->action === self::RETRY ? 'Yak could not retry. Try again in a moment.' : 'Yak could not request the review. Try again in a moment.';
    }

    protected function perform(ActionRun $run): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->findOrFail($this->threadId);
        $actions = app(ThreadTaskActions::class);

        if ($this->action === self::RETRY) {
            $run->heartbeat('Checking the pull request on GitHub');
            $run->succeed(['sentence' => $actions->retry($thread)->sentence]);

            return;
        }

        $run->heartbeat('Reading the pull request on GitHub');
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
}
