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
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

/**
 * @return Collection<int, ThreadEvent>
 */
function threadRuntimeActionEvents(Thread $thread): Collection
{
    return ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->get();
}

beforeEach(function (): void {
    fakeTurnCollaborators()['commands']->shouldReceive('interrupt')->byDefault();
});

it('stores who stopped a turn, for whom it ran, and tells a thread that has more than one person', function (): void {
    $asker = User::factory()->create(['name' => 'Jonas Lund']);
    [$thread, $run] = runningTurnFor(['driver_user_id' => User::factory()->create()->id]);
    ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => TurnMessageKind::Prompt, 'state' => TurnMessageState::Sent, 'text' => 'Do it', 'author_user_id' => $asker->id, 'author_name' => $asker->name]);
    app(ThreadParticipants::class)->record($thread, $asker);

    app(ThreadTurns::class)->stop($thread, $actor = User::factory()->create(['name' => 'Priya Nair']));

    $event = threadRuntimeActionEvents($thread)->sole();
    expect($run->refresh()->stopped_by_user_id)->toBe($actor->id)
        ->and($run->stoppedBy->is($actor))->toBeTrue()
        ->and($event->payload['kind'])->toBe('turn.stopped')
        ->and($event->payload['actor']['name'])->toBe('Priya Nair')
        ->and($event->payload['forPerson']['name'])->toBe('Jonas Lund')
        ->and($event->payload['forPerson']['id'])->toBe($asker->id)
        ->and($event->payload['text'])->toBeNull()
        ->and(app(ThreadParticipants::class)->positionOf($thread, $actor))->not->toBeNull();

    // A turn without a prompt author is for nobody.
    [$other] = runningTurnFor();
    app(ThreadParticipants::class)->record($other, $asker);
    app(ThreadTurns::class)->stop($other, $actor);
    expect(threadRuntimeActionEvents($other)->sole()->payload['forPerson'])->toBeNull();
});

it('records no action without a running turn, without a person or for the only person', function (): void {
    $idle = Thread::factory()->create();
    app(ThreadTurns::class)->stop($idle, User::factory()->create());
    expect(threadRuntimeActionEvents($idle))->toHaveCount(0);

    [$ended, $endedRun] = runningTurnFor();
    $endedRun->forceFill(['turn_state' => TurnState::Completed])->save();
    app(ThreadTurns::class)->stop($ended, User::factory()->create());
    expect(threadRuntimeActionEvents($ended))->toHaveCount(0)
        ->and($endedRun->refresh()->stopped_by_user_id)->toBeNull();

    [$byYak, $byYakRun] = runningTurnFor();
    app(ThreadTurns::class)->stop($byYak);
    expect($byYakRun->refresh()->turn_state)->toBe(TurnState::Interrupted)
        ->and($byYakRun->stopped_by_user_id)->toBeNull()
        ->and(threadRuntimeActionEvents($byYak))->toHaveCount(0);

    [$alone, $aloneRun] = runningTurnFor();
    app(ThreadTurns::class)->stop($alone, $actor = User::factory()->create());
    expect(threadRuntimeActionEvents($alone))->toHaveCount(0)
        ->and($aloneRun->refresh()->stopped_by_user_id)->toBe($actor->id);
});

it('passes the signed-in person on from the web and the app stop routes', function (): void {
    [$thread, $run] = runningTurnFor();
    $first = User::factory()->create();
    app(ThreadParticipants::class)->record($thread, $first);
    $thread->forceFill(['owner_user_id' => $first->id, 'created_by_user_id' => $first->id])->save();
    $second = User::factory()->create();

    $this->actingAs($second)->post(route('threads.stop', $thread))->assertRedirect();

    expect($run->refresh()->stopped_by_user_id)->toBe($second->id)
        ->and(threadRuntimeActionEvents($thread)->sole()->payload['actor']['id'])->toBe($second->id)
        ->and($thread->refresh()->hasSharedWork())->toBeTrue();

    [$onPhone, $phoneRun] = runningTurnFor();
    $onPhone->forceFill(['created_by_user_id' => $first->id, 'owner_user_id' => $first->id])->save();

    $this->postJson(appThreadPath($onPhone, '/stop'), [], phoneHeadersFor($first))->assertOk();

    expect($phoneRun->refresh()->stopped_by_user_id)->toBe($first->id);
});

it('stops the turn when recording the participant fails', function (): void {
    [$thread, $run] = runningTurnFor();
    $user = User::factory()->create();
    $throwing = Mockery::mock(ThreadParticipants::class);
    $throwing->shouldReceive('record', 'recordQuietly')->andThrow(new RuntimeException('participants unavailable'));
    app()->instance(ThreadParticipants::class, $throwing);

    app(ThreadTurns::class)->stop($thread, $user);

    expect($run->refresh()->turn_state)->toBe(TurnState::Interrupted)
        ->and($run->stopped_by_user_id)->toBe($user->id);
});
