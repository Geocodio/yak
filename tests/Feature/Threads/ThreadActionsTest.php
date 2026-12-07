<?php

use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

function actionEvents(Thread $thread)
{
    return ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->get();
}

function withFirstPerson(Thread $thread): User
{
    app(ThreadParticipants::class)->record($thread, $first = User::factory()->create(['name' => 'Jonas Lund']));

    return $first;
}

it('stores who stopped a turn and tells the thread', function () {
    [$thread, $run] = runningTurnFor();
    withFirstPerson($thread);
    fakeTurnCollaborators()['commands']->shouldReceive('interrupt')->byDefault();
    app(ThreadTurns::class)->stop($thread, $actor = User::factory()->create(['name' => 'Priya Nair']));

    $event = actionEvents($thread)->sole();
    expect($run->refresh()->stopped_by_user_id)->toBe($actor->id)
        ->and($run->stoppedBy->is($actor))->toBeTrue()
        ->and($event->payload['kind'])->toBe('turn.stopped')
        ->and($event->payload['actor']['name'])->toBe('Priya Nair')
        ->and($event->payload['forPerson'])->toBeNull()
        ->and($event->payload['text'])->toBeNull()
        ->and(app(ThreadParticipants::class)->positionOf($thread, $actor))->not->toBeNull();

});

it('records nothing when no turn is running', function () {
    $thread = Thread::factory()->create();
    app(ThreadTurns::class)->stop($thread, User::factory()->create());

    expect(actionEvents($thread))->toHaveCount(0);
});

it('records nothing when the turn already ended before the stop', function () {
    [$thread, $run] = runningTurnFor();
    fakeTurnCollaborators()['commands']->shouldReceive('interrupt')->byDefault();
    $run->forceFill(['turn_state' => TurnState::Completed])->save();

    app(ThreadTurns::class)->stop($thread, User::factory()->create());

    expect(actionEvents($thread))->toHaveCount(0)->and($run->refresh()->stopped_by_user_id)->toBeNull();
});

it('stops a turn without a person and records no action', function () {
    [$thread, $run] = runningTurnFor();
    fakeTurnCollaborators()['commands']->shouldReceive('interrupt')->byDefault();

    app(ThreadTurns::class)->stop($thread);

    expect($run->refresh()->turn_state)->toBe(TurnState::Interrupted)
        ->and($run->stopped_by_user_id)->toBeNull()
        ->and(actionEvents($thread))->toHaveCount(0);
});

it('passes the signed-in person from the stop route', function () {
    [$thread, $run] = runningTurnFor();
    fakeTurnCollaborators()['commands']->shouldReceive('interrupt')->byDefault();
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('threads.stop', $thread))->assertRedirect();

    expect($run->refresh()->stopped_by_user_id)->toBe($user->id);
});

it('passes the signed-in person from the app stop route', function () {
    require_once __DIR__ . '/../../Support/AppApiHelpers.php';
    [$thread, $run] = runningTurnFor();
    fakeTurnCollaborators()['commands']->shouldReceive('interrupt')->byDefault();
    $user = User::factory()->create();
    $thread->forceFill(['created_by_user_id' => $user->id, 'owner_user_id' => $user->id])->save();

    $this->postJson(appThreadPath($thread, '/stop'), [], phoneHeadersFor($user))->assertOk();

    expect($run->refresh()->stopped_by_user_id)->toBe($user->id);
});

it('names the person a stopped turn was for', function () {
    $asker = User::factory()->create(['name' => 'Jonas Lund']);
    $driver = User::factory()->create(['name' => 'Lars Berg']);
    [$thread, $run] = runningTurnFor(['driver_user_id' => $driver->id]);
    ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => TurnMessageKind::Prompt, 'state' => TurnMessageState::Sent, 'text' => 'Do it', 'author_user_id' => $asker->id, 'author_name' => $asker->name]);
    app(ThreadParticipants::class)->record($thread, $driver);
    fakeTurnCollaborators()['commands']->shouldReceive('interrupt')->byDefault();

    app(ThreadTurns::class)->stop($thread, User::factory()->create(['name' => 'Priya Nair']));

    $event = actionEvents($thread)->sole();
    expect($event->payload['forPerson']['name'])->toBe('Jonas Lund')->and($event->payload['forPerson']['id'])->toBe($asker->id);
});

it('stores no action when the only person in a thread stops Claude', function () {
    [$thread, $run] = runningTurnFor();
    fakeTurnCollaborators()['commands']->shouldReceive('interrupt')->byDefault();

    app(ThreadTurns::class)->stop($thread, $actor = User::factory()->create());

    expect(actionEvents($thread))->toHaveCount(0)->and($run->refresh()->stopped_by_user_id)->toBe($actor->id);
});

it('stores the action when a second person stops Claude in a thread that had one person', function () {
    [$thread, $run] = runningTurnFor();
    $first = withFirstPerson($thread);
    $thread->forceFill(['owner_user_id' => $first->id, 'created_by_user_id' => $first->id])->save();
    fakeTurnCollaborators()['commands']->shouldReceive('interrupt')->byDefault();
    $second = User::factory()->create(['name' => 'Priya Nair']);

    $this->actingAs($second)->post(route('threads.stop', $thread))->assertRedirect();

    expect(actionEvents($thread)->sole()->payload['actor']['id'])->toBe($second->id)
        ->and($thread->refresh()->hasSharedWork())->toBeTrue();
});

it('a stop still succeeds when recording the participant fails', function () {
    [$thread, $run] = runningTurnFor();
    fakeTurnCollaborators()['commands']->shouldReceive('interrupt')->byDefault();
    $user = User::factory()->create();
    $throwing = Mockery::mock(ThreadParticipants::class);
    $throwing->shouldReceive('record', 'recordQuietly')->andThrow(new RuntimeException('participants unavailable'));
    app()->instance(ThreadParticipants::class, $throwing);

    app(ThreadTurns::class)->stop($thread, $user);

    expect($run->refresh()->turn_state)->toBe(TurnState::Interrupted)->and($run->stopped_by_user_id)->toBe($user->id);
});
