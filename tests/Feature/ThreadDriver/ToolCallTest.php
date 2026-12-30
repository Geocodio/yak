<?php

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Models\Thread;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\YakToolAnswers;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';

function threadDriverCallId(): string
{
    return Uuid::uuid5(Uuid::NAMESPACE_URL, 'tool call')->toString();
}

/** @return array<string, mixed> */
function threadDriverToolCall(): array
{
    return ['type' => 'yak.tool_call', 'call_id' => threadDriverCallId(), 'tool' => 'other_tool', 'input' => ['limit' => 3]];
}

/** @return list<array<string, mixed>> */
function threadDriverToolResults(Thread $thread): array
{
    return array_values(array_filter(app(BrokerStreams::class)->commands("threads:{$thread->id}"), fn (array $command): bool => $command['type'] === 'tool_result'));
}

/**
 * @param  Closure(Thread, YakToolCall): YakToolResult  $handle
 */
function threadDriverRouter(Closure $handle): void
{
    app()->bind(YakToolRouter::class, fn () => new class($handle) implements YakToolRouter
    {
        public function __construct(private Closure $handle) {}

        public function handle(Thread $thread, YakToolCall $call): YakToolResult
        {
            return ($this->handle)($thread, $call);
        }
    });
}

it('runs a tool call once and answers it once, however often it arrives', function (): void {
    $calls = [];
    threadDriverRouter(function (Thread $thread, YakToolCall $call) use (&$calls): YakToolResult {
        $calls[] = [$call->tool, $call->input];

        return new YakToolResult(false, 'three threads');
    });
    [$thread, $run] = runningTurnFor();

    pushRunnerLine($thread, 1, threadDriverToolCall());
    pushRunnerLine($thread, 1, threadDriverToolCall());
    pushRunnerLine($thread, 2, threadDriverToolCall());

    expect(threadDriverToolResults($thread))->toBe([['type' => 'tool_result', 'call_id' => threadDriverCallId(), 'is_error' => false, 'content' => 'three threads']])
        ->and($calls)->toBe([['other_tool', ['limit' => 3]]])
        ->and(DB::table('thread_tool_calls')->where('thread_id', $thread->id)->whereNotNull('answered_at')->count())->toBe(1)
        ->and($run->task?->logs()->count() ?? 0)->toBe(0);
});

it('runs nothing for a tool call of a stale runner generation', function (): void {
    [$thread] = runningTurnFor();
    $thread->forceFill(['runner_generation' => 2])->save();

    pushRunnerLine($thread, 1, threadDriverToolCall());

    expect(threadDriverToolResults($thread))->toBe([])
        ->and(DB::table('thread_tool_calls')->count())->toBe(0);
});

it('turns a router exception into an error result without the secret in it', function (): void {
    threadDriverRouter(fn () => throw new RuntimeException('boom with sk-ant-secret-123'));
    [$thread] = runningTurnFor();

    pushRunnerLine($thread, 1, threadDriverToolCall());

    $results = threadDriverToolResults($thread);

    expect($results)->toHaveCount(1)
        ->and($results[0]['is_error'])->toBeTrue()
        ->and($results[0]['content'])->toContain('boom')->not->toContain('sk-ant-secret-123');
});

it('sends nothing while a result is pending and then only the first answer', function (): void {
    $runs = 0;
    threadDriverRouter(function () use (&$runs): YakToolResult {
        $runs++;

        return YakToolResult::pending();
    });
    [$thread] = runningTurnFor();

    pushRunnerLine($thread, 1, threadDriverToolCall());
    pushRunnerLine($thread, 2, threadDriverToolCall());

    $record = DB::table('thread_tool_calls')->where('thread_id', $thread->id)->first();
    expect($runs)->toBe(1)
        ->and(threadDriverToolResults($thread))->toBe([])
        ->and($record->pending_at)->not->toBeNull()
        ->and($record->answered_at)->toBeNull();

    app(YakToolAnswers::class)->answer($thread, threadDriverCallId(), new YakToolResult(true, 'first answer'));
    app(YakToolAnswers::class)->answer($thread, threadDriverCallId(), new YakToolResult(false, 'second answer'));

    expect(threadDriverToolResults($thread))->toBe([['type' => 'tool_result', 'call_id' => threadDriverCallId(), 'is_error' => true, 'content' => 'first answer']])
        ->and(DB::table('thread_tool_calls')->where('thread_id', $thread->id)->value('answered_at'))->not->toBeNull();
});

it('gives the claim back when the answer cannot be sent', function (): void {
    [$thread] = runningTurnFor();
    DB::table('thread_tool_calls')->insert(['thread_id' => $thread->id, 'call_id' => threadDriverCallId(), 'generation' => 1, 'tool' => 'slow_tool', 'created_at' => now(), 'updated_at' => now()]);
    $this->mock(ThreadCommands::class)->shouldReceive('toolResult')->once()->andThrow(new RuntimeException('broker down'));

    expect(fn () => app(YakToolAnswers::class)->answer($thread, threadDriverCallId(), new YakToolResult(false, 'x')))->toThrow(RuntimeException::class)
        ->and(DB::table('thread_tool_calls')->where('thread_id', $thread->id)->value('answered_at'))->toBeNull();
});
