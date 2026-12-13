<?php

namespace App\Jobs\Connections;

use App\DataTransferObjects\YakToolResult;
use App\Models\Thread;
use App\Services\Threads\YakToolAnswers;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * Answers a connection call that nobody answered in time, so the agent never waits for the runner's own timeout.
 */
class ExpireConnectionCallJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $threadId, public readonly string $callId, public readonly string $connectionName) {}

    public function handle(YakToolAnswers $answers): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($this->threadId);

        if ($thread !== null) {
            $answers->answer($thread, $this->callId, new YakToolResult(true, $this->connectionName . ' did not answer in time.'));
        }
    }
}
