<?php

use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/Helpers.php';

beforeEach(function () {
    Queue::fake();
    $this->user = User::factory()->create();
    $this->turns = $this->mock(ThreadTurns::class);
    $this->turns->shouldNotReceive('steer');
});

/** @return array{0: Thread, 1: YakTask} */
function messageRewriteThreadToClear(array $attributes = []): array
{
    $thread = Thread::factory()->create($attributes);

    return [$thread, YakTask::factory()->create(['thread_id' => $thread->id])];
}

it('moves the conversation to a continued thread on /clear, sends nothing and keeps a private thread private', function () {
    $this->turns->shouldNotReceive('start');
    [$thread, $task] = messageRewriteThreadToClear(['visibility' => 'private', 'owner_user_id' => $this->user->id]);

    $response = $this->actingAs($this->user)->post(route('threads.messages.store', $thread), ['message' => '/clear']);

    $new = Thread::query()->withoutVisibilityScope()->where('continued_from_thread_id', $thread->id)->sole();
    $response->assertRedirect(route('threads.show', $new))->assertSessionHas('success', 'Started a new thread continued from this one.');
    expect($thread->refresh()->isOpen())->toBeTrue()
        ->and($thread->sessions()->count())->toBe(0)
        ->and($task->refresh()->thread_id)->toBe($new->id)
        ->and(TaskRun::query()->count())->toBe(0)
        ->and($new->visibility)->toBe($thread->visibility)
        ->and($new->owner_user_id)->toBe($this->user->id);
});

it('refuses /clear while a turn runs, on a closed thread and on a thread of a computer', function (string $state, string $message) {
    $this->turns->shouldNotReceive('start');
    $factory = match ($state) {
        'closed' => Thread::factory()->closed(),
        'device' => Thread::factory()->ownedByDevice(),
        default => Thread::factory(),
    };
    $thread = $factory->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);

    if ($state === 'running') {
        TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running]);
    }

    $this->actingAs($this->user)->post(route('threads.messages.store', $thread), ['message' => '/clear'])->assertSessionHas('error', $message);

    expect(Thread::query()->count())->toBe(1);
})->with([
    'running' => ['running', 'Stop the running turn before clearing.'],
    'closed' => ['closed', 'This thread is closed.'],
    'device' => ['device', 'Your computer is working on this thread. Hand it back to Yak before sending a message.'],
]);

it('sends /clear with more text to Claude as an ordinary message', function () {
    $this->turns->shouldReceive('start')->once()->andReturn(new TaskRun);
    [$thread] = messageRewriteThreadToClear();

    $this->actingAs($this->user)->post(route('threads.messages.store', $thread), ['message' => '/clear please'])->assertSessionHas('success');

    expect(Thread::query()->count())->toBe(1);
});

it('answers a repeated /clear with the same new thread and no message uuid', function () {
    $this->turns->shouldNotReceive('start');
    [$thread] = messageRewriteThreadToClear();
    $input = messageRewriteSendInput('/clear');

    $first = app(ThreadMessageSender::class)->send($thread, $this->user, $input);
    $second = app(ThreadMessageSender::class)->send($thread, $this->user, $input);

    $new = Thread::query()->where('continued_from_thread_id', $thread->id)->sole();
    expect($first->threadId)->toBe($new->public_id)
        ->and($second)->toEqual($first)
        ->and($first->toArray())->toHaveKey('uuid', null);
});
