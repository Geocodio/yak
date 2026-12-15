<?php

namespace App\Jobs\Threads;

use App\Exceptions\ThreadActionRefused;
use App\Exceptions\ThreadSandboxNotDestroyed;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Services\Threads\ThreadDeleter;

/**
 * Deletes a thread and its sub-threads. The run belongs to the person who asked, because the thread is gone when it ends.
 */
class DeleteThreadJob extends ThreadActionJob
{
    public function __construct(int $actionRunId, public readonly int $threadId, public readonly ?string $redirectTo)
    {
        parent::__construct($actionRunId);
    }

    protected function failureMessage(): string
    {
        return 'Yak could not delete the thread. Try again in a moment.';
    }

    protected function perform(ActionRun $run): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($this->threadId);

        if ($thread === null) {
            $run->succeed(['redirectTo' => $this->redirectTo]);

            return;
        }

        $run->heartbeat('Stopping the sandboxes and removing the thread');

        try {
            app(ThreadDeleter::class)->delete($thread);
        } catch (ThreadSandboxNotDestroyed) {
            throw new ThreadActionRefused('sandbox_not_destroyed', ThreadSandboxNotDestroyed::SENTENCE, [], 409);
        }

        $run->succeed(['redirectTo' => $this->redirectTo]);
    }
}
