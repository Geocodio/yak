<?php

use App\Models\TaskLog;
use App\Models\YakTask;
use App\Services\TaskLogger;
use Illuminate\Support\Facades\Log;

test('TaskLogger::info creates a task log entry', function () {
    $task = YakTask::factory()->create();

    $log = TaskLogger::info($task, 'Task created', ['source' => 'slack']);

    expect($log)->toBeInstanceOf(TaskLog::class);
    expect($log->yak_task_id)->toBe($task->id);
    expect($log->level)->toBe('info');
    expect($log->message)->toBe('Task created');
    expect($log->metadata)->toBe(['source' => 'slack']);
});

test('TaskLogger::warning creates warning-level log', function () {
    $task = YakTask::factory()->create();

    $log = TaskLogger::warning($task, 'Task expired');

    expect($log->level)->toBe('warning');
    expect($log->message)->toBe('Task expired');
});

test('TaskLogger::error creates error-level log', function () {
    $task = YakTask::factory()->create();

    $log = TaskLogger::error($task, 'Task failed', ['error' => 'something broke']);

    expect($log->level)->toBe('error');
    expect($log->message)->toBe('Task failed');
    expect($log->metadata)->toBe(['error' => 'something broke']);
});

test('TaskLogger writes to yak log channel', function () {
    Log::shouldReceive('channel')
        ->with('yak')
        ->andReturn($channel = Mockery::mock());

    $channel->shouldReceive('info')
        ->once()
        ->withArgs(function (string $message, array $context) {
            return $message === 'Task created' && isset($context['task_id']);
        });

    $task = YakTask::factory()->create();
    TaskLogger::info($task, 'Task created');
});

test('task logs appear in task relationship', function () {
    $task = YakTask::factory()->create();

    TaskLogger::info($task, 'Task created');
    TaskLogger::info($task, 'Picked up by worker');
    TaskLogger::error($task, 'Task failed');

    $task->refresh();
    expect($task->logs)->toHaveCount(3);
    expect($task->logs->pluck('message')->all())->toBe([
        'Task created',
        'Picked up by worker',
        'Task failed',
    ]);
});

test('log entry without metadata stores null', function () {
    $task = YakTask::factory()->create();

    $log = TaskLogger::info($task, 'Task created');

    expect($log->metadata)->toBeNull();
});

test('log entries are stamped with the task\'s current attempt number', function () {
    $task = YakTask::factory()->create(['attempts' => 0]);

    $firstRun = TaskLogger::info($task, 'first attempt');

    $task->update(['attempts' => 2]);
    $secondRun = TaskLogger::info($task, 'second attempt');

    expect($firstRun->attempt_number)->toBe(1)  // floored to 1 when attempts=0
        ->and($secondRun->attempt_number)->toBe(2);
});

test('a logged error carries its reason into the yak channel so Sentry groups by cause', function () {
    Log::shouldReceive('channel')
        ->with('yak')
        ->andReturn($channel = Mockery::mock());

    $channel->shouldReceive('error')
        ->once()
        ->withArgs(function (string $message, array $context) {
            return $message === 'Task failed: Agent exited with code 137'
                && $context['fingerprint'] === ['Task failed', 'agent exited with code <n>']
                && $context['tags'] === ['task_source' => 'slack']
                && $context['error'] === "Agent exited with code 137\nstack line";
        });

    $task = YakTask::factory()->create(['source' => 'slack']);
    $log = TaskLogger::error($task, 'Task failed', ['error' => "Agent exited with code 137\nstack line"]);

    expect($log->message)->toBe('Task failed');
});

test('failures that differ only by ids, hashes or urls share a fingerprint', function () {
    $fingerprints = [];

    Log::shouldReceive('channel')
        ->with('yak')
        ->andReturn($channel = Mockery::mock());

    $channel->shouldReceive('error')
        ->twice()
        ->withArgs(function (string $message, array $context) use (&$fingerprints) {
            $fingerprints[] = $context['fingerprint'];

            return true;
        });

    $task = YakTask::factory()->create();
    TaskLogger::error($task, 'Task failed', ['error' => 'Push of a1b2c3d4e5 to https://github.com/acme/one failed after 3 tries']);
    TaskLogger::error($task, 'Task failed', ['error' => 'Push of 9f8e7d6c5b to https://github.com/acme/two failed after 5 tries']);

    expect($fingerprints[0])->toBe($fingerprints[1])
        ->and($fingerprints[0])->toBe(['Task failed', 'push of <hash> to <url> failed after <n> tries']);
});

test('a log line without an error reason keeps its message and no fingerprint', function () {
    Log::shouldReceive('channel')
        ->with('yak')
        ->andReturn($channel = Mockery::mock());

    $channel->shouldReceive('error')
        ->once()
        ->withArgs(fn (string $message, array $context) => $message === 'Task failed' && ! isset($context['fingerprint']));

    TaskLogger::error(YakTask::factory()->create(), 'Task failed');
});
