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
use Mockery\MockInterface;

function messageThread(array $state = []): array
{
    $thread = Thread::factory()->create($state);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);

    return [$thread, $task, User::factory()->create()];
}

function mockTurns(): MockInterface
{
    return test()->mock(ThreadTurns::class);
}

it('starts a turn when the thread is idle', function () {
    [$thread, $task, $user] = messageThread();
    $turns = mockTurns();
    $turns->shouldReceive('start')->once()->withArgs(fn ($t, $text, $driver, $model) => $t->is($task) && $text === 'hello' && $driver->is($user) && $model === 'opus')->andReturn(new TaskRun);
    $turns->shouldNotReceive('steer');

    $this->actingAs($user)->post(route('threads.messages.store', $thread), ['message' => 'hello', 'model' => 'opus'])
        ->assertRedirect()->assertSessionHas('success');
});

it('steers when a turn is running', function () {
    [$thread, $task, $user] = messageThread();
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running]);
    $turns = mockTurns();
    $turns->shouldReceive('steer')->once()->withArgs(fn ($t, $text, $sender, $model, $store, $source) => $t->is($thread) && $text === 'more' && $model === 'haiku' && $store instanceof Closure && $source === 'thread')->andReturn(new PendingSteeringMessage(['id' => 1]));
    $turns->shouldNotReceive('start');

    $this->actingAs($user)->post(route('threads.messages.store', $thread), ['message' => 'more', 'model' => 'haiku'])
        ->assertSessionHas('success');
});

dataset('privateThreadOutsiders', ['second user' => [false], 'admin' => [true]]);

function outsider(bool $isAdmin): User
{
    $user = User::factory()->create();
    if ($isAdmin) {
        config(['claude-accounts.admin_user_ids' => [$user->id]]);
    }

    return $user;
}

it('404s for a second user and an admin on a private thread', function (bool $isAdmin) {
    $thread = Thread::factory()->private()->create();
    YakTask::factory()->create(['thread_id' => $thread->id]);
    $other = outsider($isAdmin);
    $turns = mockTurns();
    $turns->shouldNotReceive('start');
    $turns->shouldNotReceive('steer');
    $turns->shouldNotReceive('stop');

    $this->actingAs($other)->post(route('threads.messages.store', $thread), ['message' => 'hi'])->assertNotFound();
})->with('privateThreadOutsiders');

it('404s stop for a second user and an admin on a private thread', function (bool $isAdmin) {
    $thread = Thread::factory()->private()->create();
    YakTask::factory()->create(['thread_id' => $thread->id]);
    $other = outsider($isAdmin);
    mockTurns()->shouldNotReceive('stop');

    $this->actingAs($other)->post(route('threads.stop', $thread))->assertNotFound();
})->with('privateThreadOutsiders');

it('refuses while a computer owns the thread', function () {
    [$thread, , $user] = messageThread();
    $thread->forceFill(['owner_side' => 'device', 'owner_device_id' => Device::factory()->create()->id])->save();
    $turns = mockTurns();
    $turns->shouldNotReceive('start');
    $turns->shouldNotReceive('steer');

    $this->actingAs($user)->post(route('threads.messages.store', $thread), ['message' => 'hi'])
        ->assertSessionHas('error', fn (string $message) => str_starts_with($message, 'Your computer is working on this thread'));
});

it('refuses on a closed thread', function () {
    [$thread, , $user] = messageThread(['status' => 'closed', 'closed_at' => now()]);
    $turns = mockTurns();
    $turns->shouldNotReceive('start');
    $turns->shouldNotReceive('steer');

    $this->actingAs($user)->post(route('threads.messages.store', $thread), ['message' => 'hi'])->assertSessionHas('error');
});

it('queues the message as its own request when another message won the start', function () {
    [$thread, , $user] = messageThread();
    $turns = mockTurns();
    $turns->shouldReceive('start')->once()->andThrow(new ThreadBusy('busy'));
    $turns->shouldReceive('steer')->once()->withArgs(fn ($t, $text, $sender, $model, $store, $source, $key, $isQueueOnly) => $text === 'hi' && $sender->is($user) && $source === 'thread' && $isQueueOnly === true)
        ->andReturn(new PendingSteeringMessage(['mode' => 'queue', 'uuid' => (string) Str::uuid()]));

    $this->actingAs($user)->post(route('threads.messages.store', $thread), ['message' => 'hi'])->assertSessionHas('success');
});

it('rejects empty, 20001-char and unknown-model input', function (array $input, string $field) {
    [$thread, , $user] = messageThread();
    $turns = mockTurns();
    $turns->shouldNotReceive('start');

    $this->actingAs($user)->post(route('threads.messages.store', $thread), $input)->assertSessionHasErrors($field);
})->with([
    'empty' => [['message' => ''], 'message'],
    'too long' => [['message' => str_repeat('a', 20001)], 'message'],
    'unknown model' => [['message' => 'hi', 'model' => 'gpt'], 'model'],
]);

it('stop interrupts via ThreadTurns::stop', function () {
    [$thread, , $user] = messageThread();
    mockTurns()->shouldReceive('stop')->once()->withArgs(fn ($t) => $t->is($thread));

    $this->actingAs($user)->post(route('threads.stop', $thread))->assertRedirect();
});

it('lets a share recipient stop the turn', function () {
    $owner = User::factory()->create();
    [$thread] = messageThread(['visibility' => 'private', 'owner_user_id' => $owner->id, 'created_by_user_id' => $owner->id]);
    $recipient = User::factory()->create();
    app(ThreadSharing::class)->apply($thread, $owner, ThreadShareMode::People, [$recipient->id]);
    mockTurns()->shouldReceive('stop')->once()->withArgs(fn ($t) => $t->is($thread));

    $this->actingAs($recipient)->post(route('threads.stop', $thread))->assertRedirect();
});

it('stores a steer attachment before the runner receives the steer', function () {
    Storage::fake('artifacts');
    [$thread, $task, $user] = messageThread(['runner_state' => RunnerState::Busy, 'runner_model' => 'sonnet', 'model' => 'sonnet', 'sandbox_container' => 'box']);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running]);

    $result = Mockery::mock(ProcessResult::class);
    $result->shouldReceive('failed')->andReturn(false);
    $shell = Mockery::mock(SandboxShell::class);
    $shell->shouldReceive('run')->andReturn($result);
    $shell->shouldReceive('pushFile');
    app()->bind(ThreadShell::class, fn () => $shell);

    $commands = Mockery::mock(ThreadCommands::class);
    $commands->shouldReceive('steer')->once()->withArgs(fn ($t, $uuid, $text) => str_starts_with($text, "[Yak: steer from {$user->name}]\n\nlook") && str_contains($text, '## Attached files') && str_contains($text, 'shot.png'));
    app()->instance(ThreadCommands::class, $commands);

    $this->actingAs($user)->post(route('threads.messages.store', $thread), ['message' => 'look', 'attachments' => [UploadedFile::fake()->image('shot.png')]])
        ->assertSessionHas('success');

    expect(PendingSteeringMessage::query()->first()->attachments)->toHaveCount(1);
});

it('takes a repeated send with the same key once', function () {
    [$thread, , $user] = messageThread();
    $turns = mockTurns();
    $turns->shouldReceive('start')->once()->andReturn(new TaskRun);
    $payload = ['message' => 'hello', 'send_key' => (string) Str::uuid()];

    $this->actingAs($user)->post(route('threads.messages.store', $thread), $payload)->assertSessionHas('success');
    $this->actingAs($user)->post(route('threads.messages.store', $thread), $payload)->assertSessionHas('success');
});

it('lets a refused send be repeated with the same key', function () {
    [$thread, , $user] = messageThread();
    $turns = mockTurns();
    $turns->shouldReceive('start')->once()->andThrow(new ThreadNotOwnedByYak);
    $turns->shouldReceive('start')->once()->andReturn(new TaskRun);
    $payload = ['message' => 'hello', 'send_key' => (string) Str::uuid()];

    $this->actingAs($user)->post(route('threads.messages.store', $thread), $payload)->assertSessionHas('error');
    $this->actingAs($user)->post(route('threads.messages.store', $thread), $payload)->assertSessionHas('success');
});

it('rejects a send key that is not a uuid', function () {
    [$thread, , $user] = messageThread();
    mockTurns()->shouldNotReceive('start');

    $this->actingAs($user)->post(route('threads.messages.store', $thread), ['message' => 'hello', 'send_key' => 'nope'])
        ->assertSessionHasErrors('send_key');
});

it('answers the send queue in JSON', function () {
    [$thread, , $user] = messageThread();
    $turns = mockTurns();
    $turns->shouldReceive('start')->once()->andReturn(new TaskRun);
    $turns->shouldReceive('start')->once()->andThrow(new ThreadBusy('busy'));
    $turns->shouldReceive('steer')->once()->andReturn(new PendingSteeringMessage(['mode' => 'queue', 'uuid' => (string) Str::uuid()]));

    $this->actingAs($user)->postJson(route('threads.messages.store', $thread), ['message' => 'hello'])
        ->assertSuccessful()->assertExactJson(['status' => 'sent']);
    $this->actingAs($user)->postJson(route('threads.messages.store', $thread), ['message' => 'again'])
        ->assertSuccessful()->assertExactJson(['status' => 'queued']);
});
