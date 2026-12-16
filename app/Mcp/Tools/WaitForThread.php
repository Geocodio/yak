<?php

namespace App\Mcp\Tools;

use App\Enums\ToolSource;
use App\Jobs\AnswerThreadWaitsJob;
use App\Mcp\ThreadTarget;
use App\Mcp\ThreadText;
use App\Mcp\ThreadWaitState;
use App\Mcp\ToolCaller;
use App\Mcp\ToolPending;
use App\Mcp\ToolRefused;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('wait_for_thread')]
#[Description('Wait until another thread finishes a turn, asks a question, fails or closes, then say what happened. Read only. A call waits at most about 90 seconds from a thread and 10 seconds from a local session; when it says "Still running", call it again to keep waiting. Use the id that find_threads or list_threads returned.')]
class WaitForThread extends YakTool
{
    public const int THREAD_WAIT_SECONDS = 90;

    private const int DEVICE_WAIT_SECONDS = 10;

    public const string STILL_RUNNING = 'Still running. Call wait_for_thread again to keep waiting.';

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['thread' => $schema->string()->required()];
    }

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $reference = $request->get('thread');

        try {
            $target = ThreadTarget::read($caller, is_string($reference) ? $reference : '');
        } catch (ToolRefused $refusal) {
            return Response::text(ThreadText::answer($refusal->getMessage()));
        }

        if ($caller->thread?->is($target)) {
            throw new ToolRefused('A thread cannot wait for itself. Wait for another thread, or carry on with your own work.');
        }

        if ($caller->thread !== null && DB::table('thread_tool_calls')->where('thread_id', $target->id)->where('waits_for_thread_id', $caller->thread->id)->whereNotNull('pending_at')->whereNull('answered_at')->where('wait_until', '>', now())->exists()) {
            throw new ToolRefused('Those two threads would wait on each other. Carry on with your own work, or ask the other thread to stop waiting.');
        }

        if (ThreadWaitState::isSettled($target)) {
            return Response::text(ThreadText::answer(ThreadWaitState::describe($target), $target, $caller->thread));
        }

        $snapshot = ThreadWaitState::of($target);

        if ($caller->source === ToolSource::Thread && $caller->callId !== null) {
            DB::table('thread_tool_calls')->where('thread_id', $caller->thread?->id)->where('call_id', $caller->callId)->update([
                'waits_for_thread_id' => $target->id,
                'wait_snapshot' => $snapshot,
                'wait_until' => now()->addSeconds(self::THREAD_WAIT_SECONDS),
            ]);

            AnswerThreadWaitsJob::start();

            throw new ToolPending;
        }

        // ponytail: holds a PHP worker up to 10 s per wait; move to a queued answer if many people wait at once.
        $deadline = now()->addSeconds(self::DEVICE_WAIT_SECONDS);

        while (ThreadWaitState::of($target) === $snapshot) {
            if (now()->greaterThanOrEqualTo($deadline)) {
                return Response::text(self::STILL_RUNNING);
            }

            Sleep::for(2)->seconds();
        }

        return Response::text(ThreadText::answer(ThreadWaitState::describe($target), $target, $caller->thread));
    }
}
