<?php

namespace App\Jobs\Threads;

use App\Models\ActionRun;
use App\Models\Thread;
use App\Services\Threads\ThreadCloser;

/**
 * Closes a thread: saves its work and stops its sandbox. The thread stays open when that fails.
 * `$redirectTo` is where a person who watched the thread goes once it is closed.
 */
class CloseThreadJob extends ThreadActionJob
{
    public function __construct(int $actionRunId, public readonly int $threadId, public readonly ?string $redirectTo)
    {
        parent::__construct($actionRunId);
    }

    protected function failureMessage(): string
    {
        return 'Yak could not save the work and stop the sandbox. The thread is still open.';
    }

    protected function perform(ActionRun $run): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->findOrFail($this->threadId);

        $run->heartbeat('Saving work and stopping the sandbox');
        app(ThreadCloser::class)->close($thread, 'manual');

        $run->succeed(['redirectTo' => $this->redirectTo]);
    }
}
