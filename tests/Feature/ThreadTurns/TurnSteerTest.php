<?php

use App\Enums\RunnerState;
use App\Enums\SteeringMode;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Http\Resources\ThreadMessagesData;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\QueuedMessages;
use App\Services\Threads\SteeringDelivery;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

/** @return array{0: Thread, 1: TaskRun, 2: YakTask} */
function threadTurnsRunningWithTask(): array
{
    [$thread, $run] = runningTurnFor();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $thread->forceFill(['runner_model' => 'sonnet', 'model' => 'sonnet'])->save();

    return [$thread, $run, $task];
}

function threadTurnsEndTurn(Thread $thread, TaskRun $run): void
{
    $run->forceFill(['turn_state' => TurnState::Completed])->save();
    $thread->forceFill(['runner_state' => RunnerState::Idle, 'lock_holder' => ThreadLockHolder::None])->save();
}

it('sends a steer to a running turn and keeps it on the conversation, dated by when it was sent', function (): void {
    [$thread, $run] = threadTurnsRunningWithTask();
    $order = [];
    $text = null;
    fakeTurnCollaborators()['commands']->shouldReceive('steer')->once()->andReturnUsing(function (Thread $given, string $uuid, string $sent) use (&$order, &$text): void {
        $order[] = 'steer';
        $text = $sent;
    });

    $message = app(ThreadTurns::class)->steer($thread, 'also the footer', User::factory()->create(['name' => 'Ada']), null, function () use (&$order): void {
        $order[] = 'store';
    }, 'thread');

    $turnMessage = ThreadTurnMessage::query()->where('uuid', $message->uuid)->sole();
    expect($order)->toBe(['store', 'steer'])
        ->and($text)->toBe("[Yak: steer from Ada]\n\nalso the footer")
        ->and($message->mode)->toBe(SteeringMode::Steer)
        ->and($message->author_name)->toBe('Ada')
        ->and($message->source)->toBe('thread')
        ->and($turnMessage->task_run_id)->toBe($run->id)
        ->and($turnMessage->kind)->toBe(TurnMessageKind::Steer)
        ->and($turnMessage->state)->toBe(TurnMessageState::Sent)
        ->and($turnMessage->pending_steering_message_id)->toBe($message->id);

    ThreadTurnMessage::query()->where('uuid', $message->uuid)->update(['created_at' => now()->addMinutes(3)]);
    $shown = fn (): array => collect(ThreadMessagesData::for($thread))->firstWhere('uuid', $message->uuid);

    expect($shown()['sentAt'])->toBe($message->created_at->toIso8601String());

    $message->delete();

    expect($shown()['text'])->toBe('also the footer');
});

it("does not wrap a steer of Yak's own or touch the effort without a model or effort", function (): void {
    [$thread] = threadTurnsRunningWithTask();
    $thread->forceFill(['runner_effort' => 'high', 'effort' => 'high'])->save();
    $commands = fakeTurnCollaborators()['commands'];
    $commands->shouldNotReceive('setEffort');
    $commands->shouldReceive('steer')->once()->with(Mockery::any(), Mockery::type('string'), 'already framed');

    $message = app(ThreadTurns::class)->steer($thread, 'already framed', null, null);

    expect($message->source)->toBe('system');
});

it('queues instead of steering when no turn runs or the runner is not ready', function (): void {
    fakeTurnCollaborators()['commands']->shouldNotReceive('steer');
    [$idle, $task] = threadWithTask();

    $message = app(ThreadTurns::class)->steer($idle, 'later', null, null);

    expect($message->mode)->toBe(SteeringMode::Queue)
        ->and($message->root_task_id)->toBe($task->id)
        ->and(ThreadTurnMessage::query()->count())->toBe(0);

    [$starting] = threadTurnsRunningWithTask();
    $starting->forceFill(['runner_state' => RunnerState::Starting])->save();

    expect(app(ThreadTurns::class)->steer($starting, 'later', null, null)->mode)->toBe(SteeringMode::Queue);
});

it('sends a changed model before the steer', function (): void {
    [$thread] = threadTurnsRunningWithTask();
    $commands = fakeTurnCollaborators()['commands'];
    $commands->shouldReceive('setModel')->once()->with(Mockery::any(), 'opus')->ordered();
    $commands->shouldReceive('steer')->once()->ordered();

    app(ThreadTurns::class)->steer($thread, 'think harder', null, 'opus');
});

it('sends a changed effort before the steer, also a reset to the default', function (): void {
    $commands = fakeTurnCollaborators()['commands'];

    foreach (['raised' => ['high', null], 'reset to the default' => [null, 'high']] as $case => [$effort, $runnerEffort]) {
        [$thread] = threadTurnsRunningWithTask();
        $thread->forceFill(['runner_effort' => $runnerEffort, 'effort' => $runnerEffort])->save();
        $commands->shouldReceive('setEffort')->once()->with(Mockery::on(fn (Thread $given): bool => $given->is($thread)), $effort)->globally()->ordered();
        $commands->shouldReceive('steer')->once()->with(Mockery::on(fn (Thread $given): bool => $given->is($thread)), Mockery::any(), Mockery::any())->globally()->ordered();

        app(ThreadTurns::class)->steer($thread, 'think harder', null, 'sonnet', null, 'system', null, false, $effort);

        expect($thread->fresh()->effort)->toBe($effort, $case);
    }
});

it('lets only the requester switch the model, and never by a queued request added to the current work', function (): void {
    $commands = fakeTurnCollaborators()['commands'];
    $commands->shouldReceive('startRunner', 'setEffort', 'turn');
    [$thread, $task] = threadWithTask();
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    app(ThreadTurns::class)->start($task, 'Build the export', $priya, null);
    $thread->forceFill(['runner_state' => RunnerState::Busy, 'runner_model' => 'sonnet'])->save();
    $commands->shouldReceive('steer')->times(3);
    $commands->shouldReceive('setModel')->once()->with(Mockery::any(), 'opus');

    app(ThreadTurns::class)->steer($thread, 'Think harder', $priya, 'opus', null, 'thread');
    $thread->forceFill(['runner_model' => 'sonnet'])->save();
    app(ThreadTurns::class)->steer($thread, 'Me too', $jonas, 'haiku', null, 'thread');

    expect($thread->refresh()->model)->toBe('opus');

    $thread->forceFill(['model' => 'sonnet'])->save();
    $request = app(ThreadTurns::class)->steer($thread, 'Rename it', $jonas, 'opus', null, 'thread', null, true);
    $updated = app(QueuedMessages::class)->update($task, $jonas, $request->id, SteeringMode::Steer, null);

    expect($updated->mode)->toBe(SteeringMode::Steer)
        ->and($thread->refresh()->model)->toBe('sonnet');
});

it('leaves a steer the turn already read or never read out of the next prompt', function (): void {
    $commands = fakeTurnCollaborators()['commands'];
    $commands->shouldReceive('startRunner');

    foreach (['read' => true, 'never read' => false] as $case => $wasRead) {
        [$thread, $run, $task] = threadTurnsRunningWithTask();
        $commands->shouldReceive('steer')->once();
        $steer = app(ThreadTurns::class)->steer($thread, 'Order test B', null, null, null, 'thread');

        if ($wasRead) {
            ThreadTurnMessage::query()->where('uuid', $steer->uuid)->update(['state' => TurnMessageState::Started]);
        }

        threadTurnsEndTurn($thread, $run);
        $commands->shouldReceive('turn')->once()->with(Mockery::on(fn (Thread $given): bool => $given->is($thread)), Mockery::any(), 'QA test 6');

        app(ThreadTurns::class)->start($task, 'QA test 6', null, null);

        if (! $wasRead) {
            expect(PendingSteeringMessage::query()->whereKey($steer->id)->exists())->toBeTrue($case);
        }
    }
});

it('keeps a steer that was never delivered queued as its own request behind earlier ones and a direct message', function (): void {
    [$thread, $run, $task] = threadTurnsRunningWithTask();
    $commands = fakeTurnCollaborators()['commands'];
    $thread->forceFill(['runner_state' => RunnerState::Starting])->save();
    $commands->shouldNotReceive('steer');

    $earlier = app(ThreadTurns::class)->steer($thread, 'Update the readme', User::factory()->create(['name' => 'Sam Example']), null, null, 'thread', null, true);
    $steer = app(ThreadTurns::class)->steer($thread, 'Rename the helper', User::factory()->create(['name' => 'Jonas Lund']), null, null, 'thread');

    expect($steer->fresh()->mode)->toBe(SteeringMode::Queue)
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->pluck('id')->all())->toBe([$earlier->id, $steer->id])
        ->and(PendingSteeringMessage::nextRequestFor($thread)->id)->toBe($earlier->id);

    threadTurnsEndTurn($thread, $run);
    $commands->shouldReceive('startRunner');
    $commands->shouldReceive('turn')->once()->with(Mockery::any(), Mockery::any(), 'QA test 6');

    app(ThreadTurns::class)->start($task, 'QA test 6', null, null);

    expect(PendingSteeringMessage::query()->whereKey($steer->id)->value('mode'))->toBe(SteeringMode::Queue);
});

function threadTurnsQueuedFor(YakTask $task, string $text): PendingSteeringMessage
{
    return PendingSteeringMessage::create(['root_task_id' => $task->id, 'text' => $text, 'source' => 'thread', 'mode' => 'queue', 'uuid' => (string) Str::uuid()]);
}

/** A person whose write access to the repository of the thread Yak knows. */
function threadTurnsPersonWithAccess(Thread $thread, string $access): User
{
    $repository = Repository::query()->where('slug', $thread->repo)->first() ?? Repository::factory()->create(['slug' => $thread->repo]);
    $person = User::factory()->create(['github_id' => 501]);
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $person), $access);

    return $person;
}

it('hands nothing to a running turn once the repository of a thread with private access became public', function (): void {
    [$thread, , $task] = threadTurnsRunningWithTask();
    Repository::factory()->public()->create(['slug' => $thread->repo]);
    fakeTurnCollaborators()['commands']->shouldNotReceive('steer');
    $message = threadTurnsQueuedFor($task, 'also the footer');

    expect(app(SteeringDelivery::class)->deliver($thread, $message))->toBeFalse()
        ->and(ThreadTurnMessage::query()->where('uuid', $message->uuid)->exists())->toBeFalse();
});

it('keeps an answer to a held step from Claude when its author lost write access', function (): void {
    [$thread, , $task] = threadTurnsRunningWithTask();
    $author = threadTurnsPersonWithAccess($thread, 'read');
    fakeTurnCollaborators()['commands']->shouldNotReceive('steer');
    $message = threadTurnsQueuedFor($task, 'Go on.');
    $message->forceFill(['author_user_id' => $author->id])->save();
    $hold = StepHold::factory()->create(['thread_id' => $thread->id, 'answer' => 'allow_once', 'answered_at' => now(), 'reply_message_uuid' => $message->uuid]);

    expect(app(SteeringDelivery::class)->deliver($thread, $message))->toBeFalse()
        ->and($hold->refresh()->answer)->toBeNull();
});

it('hands a taken back allowance to Claude while a step is held, and leaves the step held', function (): void {
    [$thread, $run, $task] = threadTurnsRunningWithTask();
    $author = threadTurnsPersonWithAccess($thread, 'write');
    $run->forceFill(['driver_user_id' => $author->id])->save();
    fakeTurnCollaborators()['commands']->shouldReceive('steer')->once();
    $hold = StepHold::factory()->create(['thread_id' => $thread->id]);
    $message = threadTurnsQueuedFor($task, 'Do not publish any more.');
    $message->forceFill(['author_user_id' => $author->id, 'intent' => HoldAnswerers::NARROWING_INTENT])->save();

    expect(app(SteeringDelivery::class)->deliver($thread, $message))->toBeTrue()
        ->and($hold->refresh()->answer)->toBeNull();
});
