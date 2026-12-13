<?php

namespace App\Services\Threads;

use App\DataTransferObjects\YakToolResult;
use App\Models\Thread;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Sends the answer of a Yak tool call to the runner, once. The first caller
 * claims the call by setting answered_at; every later answer is ignored. A send
 * that fails gives the claim back so the answer can be sent again.
 */
class YakToolAnswers
{
    public function __construct(private readonly ThreadCommands $commands) {}

    public function answer(Thread $thread, string $callId, YakToolResult $result): void
    {
        $claimed = DB::table('thread_tool_calls')
            ->where('thread_id', $thread->id)
            ->where('call_id', $callId)
            ->whereNull('answered_at')
            ->update(['answered_at' => now()]);

        if ($claimed === 0) {
            return;
        }

        try {
            $this->commands->toolResult($thread, $callId, $result->isError, $result->content);
        } catch (Throwable $exception) {
            DB::table('thread_tool_calls')->where('thread_id', $thread->id)->where('call_id', $callId)->update(['answered_at' => null]);

            throw $exception;
        }
    }
}
