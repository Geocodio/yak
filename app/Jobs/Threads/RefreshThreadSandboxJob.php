<?php

namespace App\Jobs\Threads;

use App\DataTransferObjects\RefreshResult;
use App\Enums\ThreadSandboxState;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Services\Threads\RefreshTriggers;
use App\Services\Threads\ThreadTurns;

/**
 * Runs the refresh commands a thread's changed files call for, in its running sandbox, for a tool call from
 * another thread or a local session.
 */
class RefreshThreadSandboxJob extends ThreadActionJob
{
    public const KIND = 'thread.refresh';

    public function __construct(int $actionRunId, public readonly int $threadId)
    {
        parent::__construct($actionRunId);
    }

    protected function failureMessage(): string
    {
        return 'Yak could not refresh the sandbox. Try again in a moment.';
    }

    protected function perform(ActionRun $run): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->findOrFail($this->threadId);

        if ($thread->sandbox_state !== ThreadSandboxState::Running || ThreadTurns::activeTurn($thread) !== null) {
            $run->succeed(['sentence' => 'Skipped: the sandbox is not running or a turn is active now.']);

            return;
        }

        $run->heartbeat('Refreshing the sandbox');
        $results = app(RefreshTriggers::class)->run($thread);
        $failed = array_filter($results, fn (RefreshResult $result): bool => ! $result->succeeded());

        if ($failed !== []) {
            $run->fail('A refresh command failed: ' . reset($failed)->command . '.');

            return;
        }

        $run->succeed(['sentence' => $results === [] ? 'Nothing to refresh.' : 'Refreshed.']);
    }
}
