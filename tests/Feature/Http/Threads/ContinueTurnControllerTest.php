<?php

use App\Enums\TurnState;
use App\Models\Device;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadBusy;
use App\Services\Threads\ThreadTurns;

/** @return array{Thread, YakTask, User} */
function threadWithEndedTurn(TurnState $state = TurnState::StoppedByGuard, array $threadState = []): array
{
    $thread = Thread::factory()->create($threadState);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => $state]);

    return [$thread, $task, User::factory()->create()];
}

it('starts a new turn after a guard stop and shows the continue prompt as its message', function () {
    [$thread, $task, $user] = threadWithEndedTurn();
    $this->mock(ThreadTurns::class)->shouldReceive('start')->once()
        ->withArgs(fn (...$arguments) => $arguments[0]->is($task) && $arguments[1] === 'Continue.' && $arguments[2]->is($user) && $arguments[3] === null && $arguments[5] === 'Continue.')
        ->andReturn(new TaskRun);

    $this->actingAs($user)->post(route('threads.continue', $thread))->assertSessionHas('success', 'Continuing.');
});

it('refuses to continue and starts nothing', function (TurnState $turnState, array $threadState, string $sentence) {
    if (isset($threadState['owner_side'])) {
        $threadState['owner_device_id'] = Device::factory()->create()->id;
    }
    [$thread, , $user] = threadWithEndedTurn($turnState, $threadState);
    $this->mock(ThreadTurns::class)->shouldNotReceive('start');

    $this->actingAs($user)->post(route('threads.continue', $thread))->assertSessionHas('error', $sentence)->assertSessionMissing('success');
})->with([
    'the last turn completed' => [TurnState::Completed, [], 'There is nothing to continue.'],
    'a closed thread' => [TurnState::StoppedByGuard, ['status' => 'closed'], 'This thread is closed.'],
    'a computer owns the thread' => [TurnState::StoppedByGuard, ['owner_side' => 'device'], 'Your computer is working on this thread. Hand it back to Yak before continuing.'],
]);

it('refuses a double click while a turn runs', function () {
    [$thread, , $user] = threadWithEndedTurn();
    $this->mock(ThreadTurns::class)->shouldReceive('start')->once()->andThrow(new ThreadBusy('busy'));

    $this->actingAs($user)->post(route('threads.continue', $thread))->assertSessionHas('error', 'This thread is already working. Give it a moment.');
});

it('does not continue a private thread of somebody else', function () {
    $thread = Thread::factory()->private()->create();
    $this->mock(ThreadTurns::class)->shouldNotReceive('start');

    $this->actingAs(User::factory()->create())->post(route('threads.continue', $thread))->assertNotFound();
});

it('sends a guest to the login page from every thread write route', function () {
    $thread = Thread::factory()->create();

    foreach (['threads.continue', 'threads.restore.retry', 'threads.messages.store', 'threads.stop', 'threads.store'] as $route) {
        $this->post(route($route, $thread))->assertRedirect(route('login'));
    }
});
