<?php

use App\Enums\RunnerState;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Http\Resources\ActionRunData;
use App\Http\Resources\ThreadSendRunData;
use App\Jobs\Threads\PrepareThreadTurnJob;
use App\Models\ActionRun;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

function sendMessageAs(User $user, $thread, string $text, string $key)
{
    return test()->actingAs($user)->postJson(route('threads.messages.store', $thread), ['message' => $text, 'send_key' => $key]);
}

it('records the message and queues the sandbox and token work instead of doing it in the request', function () {
    Queue::fake();
    Http::preventStrayRequests();
    Process::preventStrayProcesses();
    $fakes = fakeTurnCollaborators();
    $fakes['sandbox']->shouldNotReceive('ensureAwake');
    $fakes['commands']->shouldNotReceive('startRunner', 'turn');
    [$thread] = threadWithTask();
    $user = User::factory()->create();

    sendMessageAs($user, $thread, 'Cover the retry path', 'aaaaaaaa-6d5c-4d7e-9b7a-2f5d1c6a9e11')->assertOk()->assertJson(['status' => 'sent']);

    $run = TaskRun::query()->where('thread_id', $thread->id)->sole();
    $actionRun = ActionRun::query()->sole();

    expect($run->turn_state)->toBe(TurnState::Pending)
        ->and($actionRun->status)->toBe('pending')
        ->and($actionRun->kind)->toBe(PrepareThreadTurnJob::kindFor($run->id));
    Queue::assertPushed(PrepareThreadTurnJob::class, fn (PrepareThreadTurnJob $job): bool => $job->taskRunId === $run->id && $job->actionRunId === $actionRun->id);
    Http::assertNothingSent();
});

it('wakes the sandbox, prepares access and starts the turn in the job, reporting each step', function () {
    Queue::fake();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    [$thread] = threadWithTask();
    sendMessageAs(User::factory()->create(), $thread, 'Cover the retry path', 'bbbbbbbb-6d5c-4d7e-9b7a-2f5d1c6a9e11')->assertOk();
    $job = Queue::pushed(PrepareThreadTurnJob::class)->sole();
    $steps = [];
    $actionRun = ActionRun::query()->sole();

    app(ThreadTurns::class)->prepare(TaskRun::query()->sole(), function (string $step) use (&$steps, $actionRun): void {
        $steps[] = $step;
        $actionRun->heartbeat($step);
    });
    $job->handle(app(ThreadTurns::class));

    expect($steps)->toBe([ThreadTurns::STEP_SANDBOX, ThreadTurns::STEP_TURN])
        ->and(TaskRun::query()->sole()->turn_state)->toBe(TurnState::Running)
        ->and($actionRun->refresh()->status)->toBe('done');
});

it('marks the run failed and leaves the turn pending when the sandbox cannot wake', function () {
    Queue::fake();
    $fakes = fakeTurnCollaborators();
    $fakes['sandbox']->shouldReceive('ensureAwake')->andThrow(new RuntimeException('Incus at 10.0.3.7 refused ghs_secrettoken123'));
    [$thread] = threadWithTask();
    sendMessageAs(User::factory()->create(), $thread, 'Cover the retry path', 'cccccccc-6d5c-4d7e-9b7a-2f5d1c6a9e11')->assertOk();

    Queue::pushed(PrepareThreadTurnJob::class)->sole()->handle(app(ThreadTurns::class));

    $actionRun = ActionRun::query()->sole();

    expect($actionRun)->status->toBe('failed')->message->toBe('Yak could not wake the sandbox for this thread.')
        ->and(json_encode([$actionRun->message, $actionRun->result]))->not->toContain('ghs_secrettoken123')->not->toContain('10.0.3.7')
        ->and(TaskRun::query()->sole()->turn_state)->toBe(TurnState::Pending);
});

it('does not blame the sandbox when the turn fails after it woke', function () {
    Queue::fake();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner')->andThrow(new RuntimeException('No runner'));
    [$thread] = threadWithTask();
    sendMessageAs(User::factory()->create(), $thread, 'Cover the retry path', 'abababab-6d5c-4d7e-9b7a-2f5d1c6a9e11')->assertOk();

    Queue::pushed(PrepareThreadTurnJob::class)->sole()->handle(app(ThreadTurns::class));

    expect(ActionRun::query()->sole())->status->toBe('failed')->message->toBe('Yak could not start the turn.');
});

it('hands a second message sent while the turn is prepared to that turn once it starts', function () {
    Queue::fake();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner')->andReturnUsing(fn (Thread $started) => $started->forceFill(['runner_state' => RunnerState::Idle]));
    $fakes['commands']->shouldReceive('turn', 'setModel');
    [$thread] = threadWithTask();
    $user = User::factory()->create();
    sendMessageAs($user, $thread, 'Cover the retry path', 'dddddddd-6d5c-4d7e-9b7a-2f5d1c6a9e11')->assertOk();

    sendMessageAs($user, $thread, 'And add a test for it', 'eeeeeeee-6d5c-4d7e-9b7a-2f5d1c6a9e11')->assertOk();

    expect(Queue::pushed(PrepareThreadTurnJob::class))->toHaveCount(1)
        ->and(PendingSteeringMessage::query()->sole()->mode->value)->toBe('queue');

    // The runner is up once the turn starts, so the waiting message goes into the turn.
    $fakes['commands']->shouldReceive('steer')->once();
    Queue::pushed(PrepareThreadTurnJob::class)->sole()->handle(app(ThreadTurns::class));

    expect(PendingSteeringMessage::query()->sole()->mode->value)->toBe('steer');
});

it('retries a failed preparation with a new run and takes the message back on Edit', function () {
    Queue::fake();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('interrupt');
    [$thread] = threadWithTask();
    $user = User::factory()->create();
    sendMessageAs($user, $thread, 'Cover the retry path', 'ffffffff-6d5c-4d7e-9b7a-2f5d1c6a9e11')->assertOk();
    ActionRun::query()->sole()->fail('Yak could not wake the sandbox for this thread.');

    $this->actingAs($user)->postJson(route('threads.messages.retry', $thread))->assertOk();

    expect(ActionRun::query()->count())->toBe(2);
    Queue::assertPushed(PrepareThreadTurnJob::class, 2);

    $this->actingAs($user)->postJson(route('threads.messages.discard', $thread))->assertOk()->assertJson(['text' => 'Cover the retry path']);

    expect(TaskRun::query()->sole()->turn_state)->toBe(TurnState::Interrupted);
    $this->actingAs($user)->postJson(route('threads.messages.retry', $thread))->assertStatus(422);
});

it('keeps a send run pending while its job waits on a slow sandbox, and fails it once the job timeout passes', function () {
    Queue::fake();
    fakeTurnCollaborators();
    [$thread] = threadWithTask();
    sendMessageAs(User::factory()->create(), $thread, 'Cover the retry path', '11111111-6d5c-4d7e-9b7a-2f5d1c6a9e11')->assertOk();
    $actionRun = ActionRun::query()->sole();

    $this->travel(5)->minutes();

    expect(ActionRunData::for($actionRun->refresh())['status'])->toBe('pending');

    $this->travel(11)->minutes();

    expect(ActionRunData::for($actionRun->refresh())['status'])->toBe('failed');
});

it('delivers a message sent while the turn was prepared even when the cache is lost in between', function () {
    Queue::fake();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner')->andReturnUsing(fn (Thread $started) => $started->forceFill(['runner_state' => RunnerState::Idle]));
    $fakes['commands']->shouldReceive('turn', 'setModel');
    [$thread] = threadWithTask();
    $user = User::factory()->create();
    sendMessageAs($user, $thread, 'Cover the retry path', '22222222-6d5c-4d7e-9b7a-2f5d1c6a9e11')->assertOk();
    sendMessageAs($user, $thread, 'And add a test for it', '33333333-6d5c-4d7e-9b7a-2f5d1c6a9e11')->assertOk();

    Cache::flush();

    $fakes['commands']->shouldReceive('steer')->once()->with(Mockery::any(), Mockery::type('string'), Mockery::on(fn (string $text): bool => str_contains($text, 'And add a test for it')));
    Queue::pushed(PrepareThreadTurnJob::class)->sole()->handle(app(ThreadTurns::class));

    expect(PendingSteeringMessage::query()->sole())->mode->value->toBe('steer')
        ->and(ThreadTurnMessage::query()->where('kind', TurnMessageKind::Steer)->count())->toBe(1);

    // A second pass, as the sweep makes, delivers nothing twice.
    app(ThreadTurns::class)->prepare(TaskRun::query()->sole());

    expect(ThreadTurnMessage::query()->where('kind', TurnMessageKind::Steer)->count())->toBe(1);
});

it('gives the message sent after a stopped one its own run, so the job of the stopped turn cannot report for it', function () {
    Queue::fake();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('interrupt');
    [$thread] = threadWithTask();
    $user = User::factory()->create();

    sendMessageAs($user, $thread, 'First try', '11111111-6d5c-4d7e-9b7a-2f5d1c6a9e11')->assertOk();
    $this->actingAs($user)->postJson(route('threads.messages.discard', $thread))->assertOk();
    sendMessageAs($user, $thread, 'Second try', '22222222-6d5c-4d7e-9b7a-2f5d1c6a9e11')->assertOk();

    [$stopped, $current] = TaskRun::query()->where('thread_id', $thread->id)->orderBy('id')->get()->all();
    [$stoppedRun, $currentRun] = ActionRun::query()->orderBy('id')->get()->all();

    expect($stoppedRun->kind)->toBe(PrepareThreadTurnJob::kindFor($stopped->id))
        ->and($currentRun->kind)->toBe(PrepareThreadTurnJob::kindFor($current->id));
    Queue::assertPushed(PrepareThreadTurnJob::class, fn (PrepareThreadTurnJob $job): bool => $job->taskRunId === $current->id && $job->actionRunId === $currentRun->id);

    $stoppedRun->succeed();

    expect(ThreadSendRunData::for($thread->fresh())['id'])->toBe($currentRun->id);
});
