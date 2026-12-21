<?php

use App\Enums\RunnerState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadRetryReset;

function retryResetTask(array $threadAttributes = [], bool $ran = true): array
{
    $thread = Thread::factory()->create($threadAttributes);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);

    if ($ran) {
        TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id]);
    }

    return [$thread, $task];
}

it('marks a thread that already ran and ends a live runner without waiting on the sandbox', function () {
    [$thread, $task] = retryResetTask(['runner_state' => RunnerState::Idle]);
    $commands = Mockery::mock(ThreadCommands::class);
    $commands->shouldReceive('kill')->once();

    (new ThreadRetryReset($commands))->prepare($task);

    expect($thread->fresh()->fresh_session_pending)->toBeTrue();
});

it('marks without ending one when no runner is live', function () {
    [$thread, $task] = retryResetTask();
    $commands = Mockery::mock(ThreadCommands::class);
    $commands->shouldNotReceive('kill');

    (new ThreadRetryReset($commands))->prepare($task);

    expect($thread->fresh()->fresh_session_pending)->toBeTrue();
});

it('leaves a thread that never ran untouched', function () {
    [$thread, $task] = retryResetTask(ran: false);
    $commands = Mockery::mock(ThreadCommands::class);
    $commands->shouldNotReceive('kill');

    (new ThreadRetryReset($commands))->prepare($task);

    expect($thread->fresh()->fresh_session_pending)->toBeFalse();
});
