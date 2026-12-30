<?php

use App\Enums\SteeringMode;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Events\TurnFailed;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

beforeEach(function (): void {
    Event::fake([TurnFailed::class]);
});

it('interrupts a running turn once', function (): void {
    $uuid = (string) Str::uuid();
    [$thread, $run] = runningTurnFor(['prompt_uuid' => $uuid]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'uuid' => $uuid]);
    $fakes = fakeTurnCollaborators();
    $fakes['concurrency']->shouldReceive('release')->once();
    $fakes['commands']->shouldReceive('interrupt')->once();

    app(ThreadTurns::class)->stop($thread);
    app(ThreadTurns::class)->stop($thread);

    expect($run->refresh()->turn_state)->toBe(TurnState::Interrupted)
        ->and($run->completion_event_emitted_at)->not->toBeNull()
        ->and($thread->refresh()->lock_holder)->toBe(ThreadLockHolder::None)
        ->and(ThreadTurnMessage::query()->where('uuid', $uuid)->value('state'))->toBe(TurnMessageState::Cancelled);
    Event::assertDispatchedTimes(TurnFailed::class, 1);
});

it('cancels a waiting turn without a runner command, and does nothing when idle', function (): void {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldNotReceive('interrupt');
    $fakes['concurrency']->shouldNotReceive('release');
    [$idle] = threadWithTask();

    app(ThreadTurns::class)->stop($idle);

    Event::assertNotDispatched(TurnFailed::class);

    [$thread, $run] = runningTurnFor(['turn_state' => TurnState::WaitingForAccount]);
    $thread->forceFill(['blocked_reason' => ThreadBlockReason::WaitingForAccount])->save();

    app(ThreadTurns::class)->stop($thread);

    expect($run->refresh()->turn_state)->toBe(TurnState::Interrupted)
        ->and($thread->refresh()->lock_holder)->toBe(ThreadLockHolder::None)
        ->and($thread->blocked_reason)->toBeNull();
    Event::assertDispatchedTimes(TurnFailed::class, 1);
});

it('returns a steer the runner never read to the queue and cancels an unread note', function (): void {
    $uuid = (string) Str::uuid();
    [$thread, $run] = runningTurnFor(['prompt_uuid' => $uuid]);
    YakTask::factory()->create(['thread_id' => $thread->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'uuid' => $uuid]);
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

it('ends a held step on a stop only for a person who may answer it', function (): void {
    fakeTurnCollaborators();
    Repository::workspace();
    $owner = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create(['repo' => Repository::WORKSPACE_SLUG]);
    $hold = StepHold::factory()->create(['thread_id' => $thread->id, 'answerable_by' => 'drivers', 'answerer_ids' => [$owner->id]]);

    app(ThreadTurns::class)->stop($thread, User::factory()->create());

    expect($hold->refresh()->answer)->toBeNull();

    app(ThreadTurns::class)->stop($thread, $owner);

    expect($hold->refresh()->answer?->value)->toBe('ended');
});

it('leaves a held step waiting when Claude stops the turn for a person who may answer it', function (): void {
    fakeTurnCollaborators();
    Repository::workspace();
    $owner = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create(['repo' => Repository::WORKSPACE_SLUG]);
    $hold = StepHold::factory()->create(['thread_id' => $thread->id, 'answerable_by' => 'drivers', 'answerer_ids' => [$owner->id]]);

    app(ThreadTurns::class)->stop($thread, $owner, isByPerson: false);

    expect($hold->refresh()->answer)->toBeNull();
});
