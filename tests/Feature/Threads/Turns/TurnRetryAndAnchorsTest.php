<?php

use App\Enums\RunnerState;
use App\Enums\StepHoldAnswer;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadRetryReset;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

it('gives a retried thread that already ran a new session, ending a live runner and its held steps', function (RunnerState $runner, int $kills) {
    $thread = Thread::factory()->create(['runner_state' => $runner]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id]);
    $hold = StepHold::factory()->create(['thread_id' => $thread->id]);
    $commands = Mockery::mock(ThreadCommands::class);
    $commands->shouldReceive('kill')->times($kills);
    app()->instance(ThreadCommands::class, $commands);

    app(ThreadRetryReset::class)->prepare($task);

    expect($thread->fresh()->fresh_session_pending)->toBeTrue()
        ->and($hold->refresh()->answer)->toBe(StepHoldAnswer::Ended);
})->with(['live runner' => [RunnerState::Idle, 1], 'no runner' => [RunnerState::None, 0]]);

it('leaves a thread that never ran untouched', function () {
    $thread = Thread::factory()->create(['runner_state' => RunnerState::Idle]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $commands = Mockery::mock(ThreadCommands::class);
    $commands->shouldNotReceive('kill');

    (new ThreadRetryReset($commands))->prepare($task);

    expect($thread->fresh()->fresh_session_pending)->toBeFalse();
});

it('maps each task of the thread to its first message for old turn fragments', function () {
    $thread = Thread::factory()->create();
    $root = YakTask::factory()->create(['thread_id' => $thread->id]);
    $followUp = YakTask::factory()->create(['thread_id' => $thread->id, 'parent_task_id' => $root->id]);
    $elsewhere = YakTask::factory()->create(['parent_task_id' => $root->id]);
    $messageOf = fn (YakTask $task, ?TaskRun $run = null): ThreadTurnMessage => ThreadTurnMessage::factory()->create(['uuid' => (string) Str::uuid(), 'task_run_id' => ($run ?? TaskRun::factory()->create(['yak_task_id' => $task->id]))->id]);
    $first = $messageOf($root);
    $second = $messageOf($followUp);
    ThreadTurnMessage::factory()->steer()->create(['uuid' => (string) Str::uuid(), 'task_run_id' => $second->task_run_id]);
    $messageOf($followUp);
    $messageOf($elsewhere);

    $this->withoutVite()->actingAs(User::factory()->create())->get(route('threads.show', $thread))
        ->assertInertia(fn (Assert $page) => $page->where('turnAnchors', [$root->public_id => 'message-' . $first->uuid, $followUp->public_id => 'message-' . $second->uuid]));
});
