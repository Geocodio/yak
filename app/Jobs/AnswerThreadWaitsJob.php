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
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Answers the wait_for_thread calls of threads: a wait ends when the target's snapshot changed or its time ran out.
 * YakToolAnswers claims each call once, so two runs never answer the same wait twice.
 *
 * One chain runs at a time: WaitForThread starts it, each pass queues the next one 5 seconds later while open waits
 * remain, and a per-minute schedule entry restarts it when it stopped.
 */
class AnswerThreadWaitsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public const int PASS_SECONDS = 5;

    public int $tries = 1;

    public int $uniqueFor = 30;

    public function __construct()
    {
        $this->onQueue('yak-interactive');
    }

    /**
     * Queues the chain: a no-op while a pass is already queued.
     */
    public static function start(): void
    {
        self::dispatch()->delay(now()->addSeconds(self::PASS_SECONDS));
    }

    private static function openWaits(): Builder
    {
        return DB::table('thread_tool_calls')->whereNotNull('waits_for_thread_id')->whereNotNull('pending_at')->whereNull('answered_at');
    }

    public function handle(YakToolAnswers $answers, ActiveRequester $requesters): void
    {
        $waits = self::openWaits()->get();

        foreach ($waits as $row) {
            /** @var object{id: int, thread_id: int, call_id: string, generation: int, waits_for_thread_id: int, wait_snapshot: string|null, wait_until: string|null} $wait */
            $wait = $row;

            try {
                $this->answerWait($wait, $answers, $requesters);
            } catch (Throwable $failure) {
                // One failing wait never holds back the waits behind it.
                report($failure);
            }
        }

        if (self::openWaits()->exists()) {
            self::start();
        }
    }

    /**
     * @param  object{id: int, thread_id: int, call_id: string, generation: int, waits_for_thread_id: int, wait_snapshot: string|null, wait_until: string|null}  $wait
     */
    private function answerWait(object $wait, YakToolAnswers $answers, ActiveRequester $requesters): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->whereKey($wait->thread_id)->first();

        if ($thread === null || $wait->generation !== $thread->runner_generation) {
            // Nobody reads this call any more; once its time has passed it leaves the scan for good.
            if ($wait->wait_until === null || now()->greaterThanOrEqualTo($wait->wait_until)) {
                DB::table('thread_tool_calls')->where('id', $wait->id)->whereNull('answered_at')->update(['answered_at' => now()]);
            }

            return;
        }

        $target = Thread::query()->withoutGlobalScopes()->whereKey($wait->waits_for_thread_id)->first();
        $isExpired = $wait->wait_until !== null && now()->greaterThanOrEqualTo($wait->wait_until);

        if ($target !== null && ! $isExpired && ThreadWaitState::of($target) === $wait->wait_snapshot) {
            return;
        }

        $answers->answer($thread, $wait->call_id, $this->result($thread, $target, $isExpired && $target !== null && ThreadWaitState::of($target) === $wait->wait_snapshot, $requesters));
    }

    private function result(Thread $thread, ?Thread $target, bool $isStillRunning, ActiveRequester $requesters): YakToolResult
    {
        try {
            $caller = new ToolCaller($requesters->forTool($thread), $thread, ToolSource::Thread);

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
