<?php

use App\Models\YakTask;
use App\Services\TaskLogger;
use Illuminate\Support\Facades\Log;

/** Collects what reaches the yak log channel as [level, message, context]. */
function tasksG5YakLog(): ArrayObject
{
    $lines = new ArrayObject;
    $channel = Mockery::mock();
    foreach (['info', 'warning', 'error'] as $level) {
        $channel->shouldReceive($level)->andReturnUsing(function (string $message, array $context) use ($lines, $level): void {
            $lines[] = [$level, $message, $context];
        });
    }
    Log::shouldReceive('channel')->with('yak')->andReturn($channel);

    return $lines;
}

it('saves each log line on the task with its level and attempt, and writes it to the yak channel', function () {
    $lines = tasksG5YakLog();
    $task = YakTask::factory()->create(['attempts' => 0, 'source' => 'slack', 'repo' => 'acme/app']);

    $first = TaskLogger::info($task, 'Task created', ['source' => 'slack']);
    TaskLogger::warning($task, 'Task expired');
    $task->update(['attempts' => 2]);
    TaskLogger::error($task, 'Task failed');

    expect($task->logs()->orderBy('id')->get()->map->only(['level', 'message', 'metadata', 'attempt_number'])->all())->toBe([
        ['level' => 'info', 'message' => 'Task created', 'metadata' => ['source' => 'slack'], 'attempt_number' => 1],
        ['level' => 'warning', 'message' => 'Task expired', 'metadata' => null, 'attempt_number' => 1],
        ['level' => 'error', 'message' => 'Task failed', 'metadata' => null, 'attempt_number' => 2],
    ])
        ->and($first->yak_task_id)->toBe($task->id)
        ->and($lines[0])->toBe(['info', 'Task created', ['task_id' => $task->id, 'repo' => 'acme/app', 'source' => 'slack']])
        ->and($lines[2][1])->toBe('Task failed')
        ->and($lines[2][2])->not->toHaveKey('fingerprint');
});

it('puts the reason of an error in the yak channel, so Sentry groups by cause', function () {
    $lines = tasksG5YakLog();
    $task = YakTask::factory()->create(['source' => 'slack']);

    $log = TaskLogger::error($task, 'Task failed', ['error' => "\n  Agent exited with code 137\nstack line"]);
    TaskLogger::error($task, 'Task failed', ['error' => 'Push of a1b2c3d4e5 to https://github.com/acme/one failed after 3 tries']);
    TaskLogger::error($task, 'Task failed', ['error' => 'Push of 9f8e7d6c5b to https://github.com/acme/two failed after 5 tries']);
    TaskLogger::error($task, 'Task failed', ['error' => str_repeat('x', 300)]);

    expect($log->message)->toBe('Task failed')
        ->and($lines[0][1])->toBe('Task failed: Agent exited with code 137')
        ->and($lines[0][2]['fingerprint'])->toBe(['Task failed', 'agent exited with code <n>'])
        ->and($lines[0][2]['tags'])->toBe(['task_source' => 'slack'])
        ->and($lines[0][2]['error'])->toBe("\n  Agent exited with code 137\nstack line")
        ->and($lines[1][2]['fingerprint'])->toBe(['Task failed', 'push of <hash> to <url> failed after <n> tries'])
        ->and($lines[2][2]['fingerprint'])->toBe($lines[1][2]['fingerprint'])
        ->and($lines[3][1])->toBe('Task failed: ' . str_repeat('x', 199) . '…');
});
