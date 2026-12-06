<?php

use App\Enums\SteeringMode;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Events\TurnFailed;
use App\Models\PendingSteeringMessage;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Event;

require_once __DIR__ . '/../../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

it('interrupts a running turn once', function () {
    Event::fake([TurnFailed::class]);
    [$thread, $run] = runningTurnFor(['prompt_uuid' => '00000000-0000-4000-8000-000000000001']);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'uuid' => '00000000-0000-4000-8000-000000000001']);
    $fakes = fakeTurnCollaborators();
    $fakes['concurrency']->shouldReceive('release')->once();
    $fakes['commands']->shouldReceive('interrupt')->once();

    app(ThreadTurns::class)->stop($thread);
    app(ThreadTurns::class)->stop($thread);

    expect($run->refresh()->turn_state)->toBe(TurnState::Interrupted)
        ->and($run->completion_event_emitted_at)->not->toBeNull()
        ->and($thread->refresh()->lock_holder)->toBe(ThreadLockHolder::None)
        ->and(ThreadTurnMessage::query()->where('uuid', '00000000-0000-4000-8000-000000000001')->value('state'))->toBe(TurnMessageState::Cancelled);
    Event::assertDispatchedTimes(TurnFailed::class, 1);
});

it('cancels a waiting turn without a runner command', function () {
    Event::fake([TurnFailed::class]);
    [$thread, $run] = runningTurnFor(['turn_state' => TurnState::WaitingForAccount]);
    $thread->forceFill(['blocked_reason' => ThreadBlockReason::WaitingForAccount])->save();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldNotReceive('interrupt');
    $fakes['concurrency']->shouldNotReceive('release');

    app(ThreadTurns::class)->stop($thread);

    expect($run->refresh()->turn_state)->toBe(TurnState::Interrupted)
        ->and($thread->refresh()->lock_holder)->toBe(ThreadLockHolder::None)
        ->and($thread->blocked_reason)->toBeNull();
    Event::assertDispatchedTimes(TurnFailed::class, 1);
});

it('does nothing when idle', function () {
    Event::fake([TurnFailed::class]);
    [$thread] = threadWithTask();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldNotReceive('interrupt');

    app(ThreadTurns::class)->stop($thread);

    Event::assertNotDispatched(TurnFailed::class);
});

it('a steer the runner never read returns to the queue when its turn is stopped', function () {
    Event::fake([TurnFailed::class]);
    [$thread, $run] = runningTurnFor(['prompt_uuid' => '00000000-0000-4000-8000-000000000001']);
    YakTask::factory()->create(['thread_id' => $thread->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'uuid' => '00000000-0000-4000-8000-000000000001']);
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('steer')->twice();
    $fakes['commands']->shouldReceive('interrupt')->once();
    $fakes['concurrency']->shouldReceive('release')->once();
    $earlier = app(ThreadTurns::class)->steer($thread, 'Update the readme', User::factory()->create(['name' => 'Sam Example']), null, null, 'thread', null, true);
    $steer = app(ThreadTurns::class)->steer($thread, 'Rename the helper', $jonas, null, null, 'thread');
    $note = app(ThreadTurns::class)->steer($thread, 'The build is red', null, null, null, 'ci');

    expect($steer->fresh()->mode)->toBe(SteeringMode::Steer);

    app(ThreadTurns::class)->stop($thread);

    $returned = PendingSteeringMessage::queuedRequestsFor($thread)->get();

    expect($returned->pluck('id')->all())->toBe([$earlier->id, $steer->id])
        ->and($returned->last()->author_user_id)->toBe($jonas->id)
        ->and(ThreadTurnMessage::query()->where('pending_steering_message_id', $steer->id)->exists())->toBeFalse()
        ->and(ThreadTurnMessage::query()->where('pending_steering_message_id', $note->id)->value('state'))->toBe(TurnMessageState::Cancelled);
});
