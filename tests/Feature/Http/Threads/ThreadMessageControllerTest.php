<?php

use App\Contracts\SandboxShell;
use App\Enums\RunnerState;
use App\Enums\ThreadShareMode;
use App\Enums\TurnState;
use App\Models\Device;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Teleport\ThreadNotOwnedByYak;
use App\Services\Threads\ThreadBusy;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadSharing;
use App\Services\Threads\ThreadShell;
use App\Services\Threads\ThreadTurns;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** @return array{Thread, YakTask, User} */
function threadToWriteIn(array $state = []): array
{
    $thread = Thread::factory()->create($state);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);

    return [$thread, $task, User::factory()->create()];
}

it('starts a turn with the model and effort when the thread is idle', function () {
    [$thread, $task, $user] = threadToWriteIn();
    $turns = $this->mock(ThreadTurns::class);
    $turns->shouldReceive('start')->once()
        ->withArgs(fn (...$arguments) => $arguments[0]->is($task) && $arguments[1] === 'hello' && $arguments[2]->is($user) && $arguments[3] === 'opus' && $arguments[10] === 'high')
        ->andReturn(new TaskRun);
    $turns->shouldNotReceive('steer');

    $this->actingAs($user)->post(route('threads.messages.store', $thread), ['message' => 'hello', 'model' => 'opus', 'effort' => 'high'])
        ->assertRedirect()->assertSessionHas('success', 'Message sent.');
});

it('sends to a running turn, or queues behind it when asked to', function (?string $delivery, bool $isQueueOnly) {
    [$thread, $task, $user] = threadToWriteIn();
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running]);
    $turns = $this->mock(ThreadTurns::class);
    $turns->shouldReceive('steer')->once()
        ->withArgs(fn (...$arguments) => $arguments[0]->is($thread) && $arguments[1] === 'more' && $arguments[2]->is($user) && $arguments[3] === 'haiku' && $arguments[4] instanceof Closure && $arguments[5] === 'thread' && $arguments[7] === $isQueueOnly)
        ->andReturn(new PendingSteeringMessage(['mode' => $isQueueOnly ? 'queue' : 'steer']));
    $turns->shouldNotReceive('start');

    $this->actingAs($user)->post(route('threads.messages.store', $thread), ['message' => 'more', 'model' => 'haiku', 'delivery' => $delivery])
        ->assertSessionHas('success');
})->with([
    'by default' => [null, false],
    'after the turn' => ['after_turn', true],
]);

it('hides a private thread from a second user and from an admin', function (bool $isAdmin, string $route) {
    $thread = Thread::factory()->private()->create();
    YakTask::factory()->create(['thread_id' => $thread->id]);
    $turns = $this->mock(ThreadTurns::class);
    $turns->shouldNotReceive('start');
    $turns->shouldNotReceive('steer');
    $turns->shouldNotReceive('stop');

    $this->actingAs(User::factory()->create(['is_admin' => $isAdmin]))->post(route($route, $thread), ['message' => 'hi'])->assertNotFound();
})->with(['second user' => [false], 'admin' => [true]])->with(['threads.messages.store', 'threads.stop']);

it('refuses a message while a computer owns the thread', function () {
    [$thread, , $user] = threadToWriteIn();
    $thread->forceFill(['owner_side' => 'device', 'owner_device_id' => Device::factory()->create()->id])->save();
    $turns = $this->mock(ThreadTurns::class);
    $turns->shouldNotReceive('start');
    $turns->shouldNotReceive('steer');

    $sentence = 'Your computer is working on this thread. Hand it back to Yak before sending a message.';
    $this->actingAs($user)->post(route('threads.messages.store', $thread), ['message' => 'hi'])->assertSessionHas('error', $sentence);
    $this->postJson(route('threads.messages.store', $thread), ['message' => 'hi'])->assertUnprocessable()->assertExactJson(['message' => $sentence]);
});

it('refuses a message on a closed thread', function () {
    [$thread, , $user] = threadToWriteIn(['status' => 'closed', 'closed_at' => now()->subYear()]);
    $turns = $this->mock(ThreadTurns::class);
    $turns->shouldNotReceive('start');
    $turns->shouldNotReceive('steer');

    $this->actingAs($user)->post(route('threads.messages.store', $thread), ['message' => 'hi'])->assertSessionHas('error', 'This thread is closed.');
});

it('rejects a bad message and sends nothing', function (array $input, string $field) {
    [$thread, , $user] = threadToWriteIn();
    $turns = $this->mock(ThreadTurns::class);
    $turns->shouldNotReceive('start');
    $turns->shouldNotReceive('steer');

    $this->actingAs($user)->post(route('threads.messages.store', $thread), ['message' => 'hi', ...$input])->assertSessionHasErrors($field);
})->with([
    'empty' => [['message' => ''], 'message'],
    'too long' => [['message' => str_repeat('a', 20001)], 'message'],
    'unknown model' => [['model' => 'gpt'], 'model'],
    'unknown effort' => [['effort' => 'extreme'], 'effort'],
    'unknown intent' => [['intent' => 'deploy'], 'intent'],
    'an acknowledgement that is no boolean' => [['acknowledged_private_publish' => 'maybe'], 'acknowledged_private_publish'],
    'a send key that is no uuid' => [['send_key' => 'nope'], 'send_key'],
    'unknown delivery' => [['delivery' => 'now'], 'delivery'],
    '101 held steps' => [['hold_ids' => array_fill(0, 101, '1')], 'hold_ids'],
    'a held step id too long' => [['hold_ids' => [str_repeat('1', 41)]], 'hold_ids.0'],
    'a wrong file label' => [['attachment_refs' => ['Picture 1']], 'attachment_refs.0'],
]);

it('takes a message of 20000 characters', function () {
    [$thread, , $user] = threadToWriteIn();
    $this->mock(ThreadTurns::class)->shouldReceive('start')->once()->andReturn(new TaskRun);

    $this->actingAs($user)->post(route('threads.messages.store', $thread), ['message' => str_repeat('a', 20000)])->assertSessionHasNoErrors();
});

it('queues the message as its own request when another message won the start', function () {
    [$thread, , $user] = threadToWriteIn();
    $turns = $this->mock(ThreadTurns::class);
    $turns->shouldReceive('start')->twice()->andReturnUsing(fn () => new TaskRun, fn () => throw new ThreadBusy('busy'));
    $turns->shouldReceive('steer')->once()
        ->withArgs(fn (...$arguments) => $arguments[1] === 'again' && $arguments[2]->is($user) && $arguments[5] === 'thread' && $arguments[7] === true)
        ->andReturn(new PendingSteeringMessage(['mode' => 'queue', 'uuid' => (string) Str::uuid()]));

    // The send queue of the page asks for JSON, so a send survives navigation.
    $this->actingAs($user)->postJson(route('threads.messages.store', $thread), ['message' => 'hello'])->assertOk()->assertExactJson(['status' => 'sent']);
    $this->postJson(route('threads.messages.store', $thread), ['message' => 'again'])->assertOk()->assertExactJson(['status' => 'queued']);
});

it('takes a repeated send with the same key once', function () {
    [$thread, , $user] = threadToWriteIn();
    $this->mock(ThreadTurns::class)->shouldReceive('start')->once()->andReturn(new TaskRun);
    $payload = ['message' => 'hello', 'send_key' => (string) Str::uuid()];

    $this->actingAs($user)->post(route('threads.messages.store', $thread), $payload)->assertSessionHas('success');
    $this->post(route('threads.messages.store', $thread), $payload)->assertSessionHas('success');
});

it('lets a refused send be repeated with the same key', function () {
    [$thread, , $user] = threadToWriteIn();
    $turns = $this->mock(ThreadTurns::class);
    $turns->shouldReceive('start')->once()->andThrow(new ThreadNotOwnedByYak);
    $turns->shouldReceive('start')->once()->andReturn(new TaskRun);
    $payload = ['message' => 'hello', 'send_key' => (string) Str::uuid()];

    $this->actingAs($user)->post(route('threads.messages.store', $thread), $payload)->assertSessionHas('error');
    $this->post(route('threads.messages.store', $thread), $payload)->assertSessionHas('success');
});

it('stops the turn for a teammate and for a person the private thread is shared with', function (bool $isPrivate) {
    $owner = User::factory()->create();
    [$thread, , $user] = threadToWriteIn($isPrivate ? ['visibility' => 'private', 'owner_user_id' => $owner->id] : []);
    if ($isPrivate) {
        app(ThreadSharing::class)->apply($thread, $owner, ThreadShareMode::People, [$user->id]);
    }
    $this->mock(ThreadTurns::class)->shouldReceive('stop')->once()
        ->withArgs(fn (Thread $stopped, User $actor) => $stopped->is($thread) && $actor->is($user));

    $this->actingAs($user)->post(route('threads.stop', $thread))->assertRedirect()->assertSessionHas('success', 'Stopped.');
})->with(['teammate' => [false], 'share recipient' => [true]]);

it('stores a steer attachment before the runner receives the steer', function () {
    Storage::fake('artifacts');
    [$thread, $task, $user] = threadToWriteIn(['runner_state' => RunnerState::Busy, 'runner_model' => 'sonnet', 'model' => 'sonnet', 'sandbox_container' => 'box']);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running]);

    $result = Mockery::mock(ProcessResult::class);
    $result->shouldReceive('failed')->andReturn(false);
    $shell = Mockery::mock(SandboxShell::class);
    $shell->shouldReceive('run')->andReturn($result);
    $shell->shouldReceive('pushFile');
    app()->bind(ThreadShell::class, fn () => $shell);

    $this->mock(ThreadCommands::class)->shouldReceive('steer')->once()
        ->withArgs(fn ($steered, $uuid, $text) => str_starts_with($text, "[Yak: steer from {$user->name}]\n\nlook") && str_contains($text, '## Attached files') && str_contains($text, 'shot.png'));

    $this->actingAs($user)->post(route('threads.messages.store', $thread), ['message' => 'look', 'attachments' => [UploadedFile::fake()->image('shot.png')]])
        ->assertSessionHas('success');

    expect(PendingSteeringMessage::query()->sole()->attachments)->toHaveCount(1);
});
