<?php

namespace App\Http\Resources;

use App\Jobs\Threads\PrepareThreadTurnJob;
use App\Models\Thread;
use App\Services\Remote\ActionRuns;
use App\Services\Threads\ThreadTurns;

/**
 * Where the preparation of the thread's latest message has got to, while that message still waits for its turn to
 * start. The array shape is the source of truth for the `ActionRun` type in resources/js/types/async.ts.
 */
final class ThreadSendRunData
{
    /**
     * Null once the turn runs or the thread has nothing waiting.
     *
     * @return array{id: int, kind: string, status: 'pending'|'done'|'failed', message: ?string, result: array<string, mixed>|null, startedAt: string, finishedAt: ?string}|null
     */
    public static function for(Thread $thread): ?array
    {
        $turn = ThreadTurns::activeTurn($thread);
        $run = $turn === null ? null : ActionRuns::latest($thread, PrepareThreadTurnJob::kindFor($turn->id));

        if ($run === null || $turn === null || ! in_array($turn->getAttribute('turn_state'), ThreadTurns::WAITING_STATES, true)) {
            return null;
        }

        $data = ActionRunData::for($run);

        return $data['status'] === 'done' ? null : $data;
    }
}
