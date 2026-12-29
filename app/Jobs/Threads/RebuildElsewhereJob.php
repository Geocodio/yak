<?php

namespace App\Jobs\Threads;

use App\Models\ActionRun;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\Sandboxes\LostServers;
use App\Services\Threads\ThreadRecovery;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use RuntimeException;

/**
 * Gives up the sandbox on a server that does not answer and builds a new one on another server. After a crash the next
 * run finds what is done: once the thread has no sandbox, it waits, restores and starts its turn like any other.
 */
class RebuildElsewhereJob extends ThreadActionJob
{
    public const string KIND = 'thread.rebuild-elsewhere';

    /** In the result of a run that a person started who confirmed that unpublished work may go. */
    public const string CONFIRMED = 'losesUnpublishedWork';

    public const string STEP_LEAVE = 'Leaving the lost server';

    public const string STEP_REBUILD = 'Rebuilding on another server';

    public const TIMEOUT_SECONDS = 900;

    public int $timeout = self::TIMEOUT_SECONDS;

    /** A wake that hangs on the lost server holds the sandbox until its command gives up. */
    private const int HELD_RETRY_SECONDS = 15;

    private const int HELD_LIMIT_MINUTES = 15;

    protected function perform(ActionRun $run): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->findOrFail($run->subject_id);
        $lost = app(LostServers::class);

        // An earlier try of this job left the server, and the thread can have its new sandbox since.
        $hasLeft = max([0, ...array_values($thread->left_sandbox_servers ?? [])]) >= $run->created_at->getTimestamp();

        if (! $hasLeft) {
            if (! $thread->isWithoutSandbox()) {
                $run->heartbeat(self::STEP_LEAVE);
                $lost->assertMayRebuild($thread);
            }

            if (! app(ThreadSandbox::class)->abandon($thread, ($run->result[self::CONFIRMED] ?? false) === true ? $run->startedBy : null)) {
                $this->waitForSandbox($run);

                return;
            }
        }

        $run->heartbeat(self::STEP_REBUILD);
        // The server of the new sandbox can be silent by now, which is a wait of its own.
        $lost->isLost($thread->refresh()) || $lost->release($thread);
        $turn = ThreadTurns::activeTurn($thread->refresh());

        if ($turn instanceof TaskRun) {
            app(ThreadTurns::class)->prepare($turn);
        } elseif ($thread->isWithoutSandbox()) {
            // Without a turn or a waiting message somebody only looks at the sandbox, which comes back all the same.
            app(ThreadRecovery::class)->retryRestore($thread, $run->startedBy);
        }
    }

    private function waitForSandbox(ActionRun $run): void
    {
        if ($run->created_at->lt(now()->subMinutes(self::HELD_LIMIT_MINUTES))) {
            throw new RuntimeException("The sandbox of thread {$run->subject_id} stayed in use.");
        }

        $this->isWaiting = true;
        self::dispatch($run->id)->delay(now()->addSeconds(self::HELD_RETRY_SECONDS));
    }

    protected function failureMessage(): string
    {
        return 'Yak could not leave the lost server. Try again in a minute.';
    }
}
