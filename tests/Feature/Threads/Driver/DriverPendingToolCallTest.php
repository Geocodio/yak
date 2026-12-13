<?php

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Models\Thread;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\YakToolAnswers;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../../../Support/ThreadTurnHelpers.php';

const PENDING_CALL_ID = '0f8e7d6c-5b4a-4c3d-8e2f-1a0b9c8d7e6f';

/**
 * @return array<string, mixed>
 */
function pendingToolCallLine(): array
{
    return ['type' => 'yak.tool_call', 'call_id' => PENDING_CALL_ID, 'tool' => 'slow_tool', 'input' => []];
}

/**
 * @return list<array<string, mixed>>
 */
function pendingToolResults(Thread $thread): array
{
    return array_values(array_filter(
        app(BrokerStreams::class)->commands('threads:' . $thread->id),
        fn (array $command): bool => $command['type'] === 'tool_result',
    ));
}

function bindCountingRouter(ArrayObject $calls, YakToolResult $result): void
{
    app()->bind(YakToolRouter::class, fn () => new class($calls, $result) implements YakToolRouter
    {
        public function __construct(private ArrayObject $calls, private YakToolResult $result) {}

        public function handle(Thread $thread, YakToolCall $call): YakToolResult
        {
            $this->calls['count']++;

            return $this->result;
        }
    });
}

it('sends nothing for a pending result and answers it once', function () {
    bindCountingRouter(new ArrayObject(['count' => 0]), YakToolResult::pending());
    [$thread] = runningTurnFor();

    pushRunnerLine($thread, 1, pendingToolCallLine());

    $record = DB::table('thread_tool_calls')->where('thread_id', $thread->id)->first();
    expect(pendingToolResults($thread))->toBe([])
        ->and($record->pending_at)->not->toBeNull()
        ->and($record->answered_at)->toBeNull();

    app(YakToolAnswers::class)->answer($thread, PENDING_CALL_ID, new YakToolResult(false, 'first answer'));
    app(YakToolAnswers::class)->answer($thread, PENDING_CALL_ID, new YakToolResult(false, 'second answer'));

    expect(pendingToolResults($thread))->toBe([['type' => 'tool_result', 'call_id' => PENDING_CALL_ID, 'is_error' => false, 'content' => 'first answer']])
        ->and(DB::table('thread_tool_calls')->where('thread_id', $thread->id)->value('answered_at'))->not->toBeNull();
});

it('does not run the router again for a repeated call of a pending tool', function () {
    $calls = new ArrayObject(['count' => 0]);
    bindCountingRouter($calls, YakToolResult::pending());
    [$thread] = runningTurnFor();

    pushRunnerLine($thread, 1, pendingToolCallLine());
    pushRunnerLine($thread, 2, pendingToolCallLine());

    expect($calls['count'])->toBe(1)
        ->and(pendingToolResults($thread))->toBe([]);
});

it('ignores an answer after the first one', function () {
    [$thread] = runningTurnFor();
    DB::table('thread_tool_calls')->insert(['thread_id' => $thread->id, 'call_id' => PENDING_CALL_ID, 'generation' => 1, 'tool' => 'slow_tool', 'created_at' => now(), 'updated_at' => now()]);

    app(YakToolAnswers::class)->answer($thread, PENDING_CALL_ID, new YakToolResult(true, 'late error'));
    app(YakToolAnswers::class)->answer($thread, PENDING_CALL_ID, new YakToolResult(false, 'later answer'));

    expect(pendingToolResults($thread))->toBe([['type' => 'tool_result', 'call_id' => PENDING_CALL_ID, 'is_error' => true, 'content' => 'late error']]);
});

it('gives the claim back when the answer cannot be sent', function () {
    [$thread] = runningTurnFor();
    DB::table('thread_tool_calls')->insert(['thread_id' => $thread->id, 'call_id' => PENDING_CALL_ID, 'generation' => 1, 'tool' => 'slow_tool', 'created_at' => now(), 'updated_at' => now()]);
    $this->mock(ThreadCommands::class)->shouldReceive('toolResult')->once()->andThrow(new RuntimeException('broker down'));

    expect(fn () => app(YakToolAnswers::class)->answer($thread, PENDING_CALL_ID, new YakToolResult(false, 'x')))->toThrow(RuntimeException::class)
        ->and(DB::table('thread_tool_calls')->where('thread_id', $thread->id)->value('answered_at'))->toBeNull();
});
