<?php

namespace App\Jobs;

use App\DataTransferObjects\YakToolResult;
use App\Enums\ToolSource;
use App\Mcp\ThreadTarget;
use App\Mcp\ThreadText;
use App\Mcp\ThreadWaitState;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Mcp\Tools\WaitForThread;
use App\Models\Thread;
use App\Services\Threads\ActiveRequester;
use App\Services\Threads\YakToolAnswers;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Answers the wait_for_thread calls of threads: a wait ends when the target's snapshot changed or its time ran out.
 * YakToolAnswers claims each call once, so two runs never answer the same wait twice.
 */
class AnswerThreadWaitsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(YakToolAnswers $answers, ActiveRequester $requesters): void
    {
        $waits = DB::table('thread_tool_calls')->whereNotNull('waits_for_thread_id')->whereNotNull('pending_at')->whereNull('answered_at')->get();

        foreach ($waits as $wait) {
            try {
                $this->answerWait($wait, $answers, $requesters);
            } catch (Throwable $failure) {
                // One failing wait never holds back the waits behind it.
                report($failure);
            }
        }
    }

    private function answerWait(object $wait, YakToolAnswers $answers, ActiveRequester $requesters): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($wait->thread_id);

        if ($thread === null || $wait->generation !== $thread->runner_generation) {
            // Nobody reads this call any more; once its time has passed it leaves the scan for good.
            if ($wait->wait_until === null || now()->greaterThanOrEqualTo($wait->wait_until)) {
                DB::table('thread_tool_calls')->where('id', $wait->id)->whereNull('answered_at')->update(['answered_at' => now()]);
            }

            return;
        }

        $target = Thread::query()->withoutGlobalScopes()->find($wait->waits_for_thread_id);
        $isExpired = $wait->wait_until !== null && now()->greaterThanOrEqualTo($wait->wait_until);

        if ($target !== null && ! $isExpired && ThreadWaitState::of($target) === $wait->wait_snapshot) {
            return;
        }

        $answers->answer($thread, $wait->call_id, $this->result($thread, $target, $isExpired && $target !== null && ThreadWaitState::of($target) === $wait->wait_snapshot, $requesters));
    }

    private function result(Thread $thread, ?Thread $target, bool $isStillRunning, ActiveRequester $requesters): YakToolResult
    {
        try {
            $caller = new ToolCaller($requesters->for($thread), $thread, ToolSource::Thread);

            if ($target === null) {
                throw new ToolRefused(ThreadTarget::NOT_FOUND);
            }

            ThreadTarget::read($caller, $target->public_id);
        } catch (ToolRefused $refusal) {
            return new YakToolResult(false, ThreadText::answer($refusal->getMessage()));
        }

        return new YakToolResult(false, $isStillRunning ? WaitForThread::STILL_RUNNING : ThreadText::answer(ThreadWaitState::describe($target), $target, $thread));
    }
}
