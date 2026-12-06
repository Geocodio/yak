<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Enums\QueuePauseReason;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\User;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

/**
 * Priya's turn runs; Jonas and then Sam wrote while it ran, so their messages wait as their own requests.
 *
 * @return array{thread: Thread, run: TaskRun, priya: User, jonas: User, sam: User, first: PendingSteeringMessage, second: PendingSteeringMessage, fakes: array<string, mixed>}
 */
function queueWithTwoWaiting(): array
{
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'interrupt', 'steer');
    [$thread, $task] = threadWithTask();
    [$priya, $jonas, $sam] = [User::factory()->create(['name' => 'Priya Nair']), User::factory()->create(['name' => 'Jonas Lund']), User::factory()->create(['name' => 'Sam Example'])];
    $run = app(ThreadTurns::class)->start($task, 'Add the export', $priya, null);
    $send = fn (User $person, string $text) => app(ThreadMessageSender::class)->send($thread, $person, new ThreadMessageInput($text, null, null, (string) Str::uuid(), MessageDelivery::Steer, null));
    $send($jonas, 'Rename the helper');
    $send($sam, 'Update the readme');
    [$first, $second] = PendingSteeringMessage::queuedRequestsFor($thread)->get()->all();

    return compact('thread', 'run', 'priya', 'jonas', 'sam', 'first', 'second', 'fakes');
}

function queueActions(Thread $thread): array
{
    return ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->orderBy('sequence')->get()->pluck('payload.kind')->all();
}

function newRunsAfter(Thread $thread, TaskRun $run): int
{
    return TaskRun::query()->where('thread_id', $thread->id)->where('id', '>', $run->id)->count();
}

it('a stop pauses the queue under the stopper\'s name and Resume starts the next request', function () {
    ['thread' => $thread, 'run' => $run, 'priya' => $priya, 'jonas' => $jonas, 'first' => $first] = queueWithTwoWaiting();

    $this->actingAs($priya)->post(route('threads.stop', $thread))->assertRedirect();

    $thread->refresh();
    expect($thread->queue_paused_reason)->toBe(QueuePauseReason::Stopped)
        ->and($thread->queue_paused_by_user_id)->toBe($priya->id)
        ->and($thread->queue_paused_at)->not->toBeNull()
        ->and(newRunsAfter($thread, $run))->toBe(0);

    $this->actingAs($jonas)->post(route('threads.queue.resume', $thread))->assertRedirect();

    $started = TaskRun::query()->where('thread_id', $thread->id)->where('id', '>', $run->id)->sole();
    expect($thread->refresh()->queue_paused_reason)->toBeNull()
        ->and($thread->queue_paused_by_user_id)->toBeNull()
        ->and($started->driver_user_id)->toBe($jonas->id)
        ->and($started->prompt)->toContain('Rename the helper')->not->toContain('Update the readme')
        ->and(PendingSteeringMessage::query()->whereKey($first->id)->exists())->toBeFalse()
        ->and(queueActions($thread))->toContain('turn.stopped', 'queue.resumed');
});

it('pauses the queue after a failed turn and starts nothing until someone resumes', function () {
    ['thread' => $thread, 'run' => $run, 'jonas' => $jonas] = queueWithTwoWaiting();

    $this->travel(241)->minutes();
    app(ThreadDriver::class)->tick();

    $thread->refresh();
    expect($run->refresh()->turn_state)->toBe(TurnState::StoppedByGuard)
        ->and($thread->queue_paused_reason)->toBe(QueuePauseReason::Failed)
        ->and($thread->queue_paused_by_user_id)->toBeNull()
        ->and(newRunsAfter($thread, $run))->toBe(0);

    $this->actingAs($jonas)->post(route('threads.queue.resume', $thread))->assertRedirect();

    expect(newRunsAfter($thread, $run))->toBe(1);
});

it('a direct message after a stop runs alone and Resume waits for it to finish', function () {
    ['thread' => $thread, 'run' => $run, 'priya' => $priya, 'jonas' => $jonas, 'first' => $first] = queueWithTwoWaiting();
    $this->actingAs($priya)->post(route('threads.stop', $thread))->assertRedirect();

    app(ThreadMessageSender::class)->send($thread->refresh(), $priya, new ThreadMessageInput('Try the other approach', null, null, (string) Str::uuid(), MessageDelivery::Steer, null));
    $direct = TaskRun::query()->where('thread_id', $thread->id)->where('id', '>', $run->id)->sole();

    expect($direct->prompt)->toContain('Try the other approach')->not->toContain('Rename the helper');

    $this->actingAs($jonas)->post(route('threads.queue.resume', $thread))->assertRedirect();

    expect(newRunsAfter($thread, $run))->toBe(1)
        ->and(PendingSteeringMessage::query()->whereKey($first->id)->exists())->toBeTrue();

    $direct->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now()])->save();
    Thread::query()->whereKey($thread->id)->update(['lock_holder' => ThreadLockHolder::None->value, 'lock_turn_id' => null]);
    app(QueuedMessageRunner::class)->afterTurn($direct->refresh());

    $next = TaskRun::query()->where('thread_id', $thread->id)->where('id', '>', $direct->id)->sole();
    expect($next->prompt)->toContain('Rename the helper')->and($next->driver_user_id)->toBe($jonas->id);
});

it('resumes an idle paused queue at once', function () {
    ['thread' => $thread, 'run' => $run, 'priya' => $priya, 'sam' => $sam] = queueWithTwoWaiting();
    $this->actingAs($priya)->post(route('threads.stop', $thread))->assertRedirect();

    expect(ThreadTurns::activeTurn($thread->refresh()))->toBeNull();

    $this->actingAs($sam)->post(route('threads.queue.resume', $thread))->assertRedirect();

    expect(ThreadTurns::activeTurn($thread->refresh()))->not->toBeNull()
        ->and(newRunsAfter($thread, $run))->toBe(1);
});

it('stores no pause and no action for a person alone who stops with nothing waiting', function () {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'interrupt');
    [$thread, $task] = threadWithTask();
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    app(ThreadTurns::class)->start($task, 'Add the export', $priya, null);

    $this->actingAs($priya)->post(route('threads.stop', $thread))->assertRedirect();

    expect($thread->refresh()->queue_paused_reason)->toBeNull()
        ->and($thread->queue_paused_by_user_id)->toBeNull()
        ->and($thread->queue_paused_at)->toBeNull()
        ->and(queueActions($thread))->toBe([]);
});

it('records who resumed the queue in a shared thread and stores no action alone', function () {
    ['thread' => $thread, 'priya' => $priya, 'jonas' => $jonas] = queueWithTwoWaiting();
    $this->actingAs($priya)->post(route('threads.stop', $thread))->assertRedirect();
    $this->actingAs($jonas)->post(route('threads.queue.resume', $thread))->assertRedirect();

    $resumed = ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->get()->firstWhere('payload.kind', 'queue.resumed');

    expect($resumed->payload['actor']['name'])->toBe('Jonas Lund');

    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'interrupt');
    [$soloThread, $soloTask] = threadWithTask();
    $solo = User::factory()->create();
    app(ThreadTurns::class)->start($soloTask, 'Add the export', $solo, null);
    app(ThreadMessageSender::class)->send($soloThread, $solo, new ThreadMessageInput('Then the docs', null, null, (string) Str::uuid(), MessageDelivery::AfterTurn, null));
    $this->actingAs($solo)->post(route('threads.stop', $soloThread))->assertRedirect();
    $this->actingAs($solo)->post(route('threads.queue.resume', $soloThread))->assertRedirect();

    expect(queueActions($soloThread))->toBe([]);
});

it('reorders the waiting requests and records whose request moved up', function () {
    ['thread' => $thread, 'priya' => $priya, 'first' => $first, 'second' => $second] = queueWithTwoWaiting();

    $this->actingAs($priya)->put(route('threads.queue.order', $thread), ['ids' => [$second->id, $first->id]])->assertRedirect();

    $moved = ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->get()->firstWhere('payload.kind', 'queue.reordered');

    expect(PendingSteeringMessage::queuedRequestsFor($thread)->pluck('id')->all())->toBe([$second->id, $first->id])
        ->and($moved->payload['actor']['name'])->toBe('Priya Nair')
        ->and($moved->payload['forPerson']['name'])->toBe('Sam Example');
});

it('records a person moving their own request up without naming them as its owner', function () {
    ['thread' => $thread, 'sam' => $sam, 'first' => $first, 'second' => $second] = queueWithTwoWaiting();

    $this->actingAs($sam)->put(route('threads.queue.order', $thread), ['ids' => [$second->id, $first->id]])->assertRedirect();

    $moved = ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->get()->firstWhere('payload.kind', 'queue.reordered');

    expect(PendingSteeringMessage::queuedRequestsFor($thread)->pluck('id')->all())->toBe([$second->id, $first->id])
        ->and($moved?->payload['actor']['name'])->toBe('Sam Example')
        ->and($moved?->payload['forPerson'])->toBeNull();
});

it('records nothing for an order that did not change', function () {
    ['thread' => $thread, 'sam' => $sam, 'first' => $first, 'second' => $second] = queueWithTwoWaiting();

    $this->actingAs($sam)->put(route('threads.queue.order', $thread), ['ids' => [$first->id, $second->id]])->assertRedirect();

    expect(queueActions($thread))->not->toContain('queue.reordered');
});

it('refuses an order that does not match the waiting requests', function () {
    ['thread' => $thread, 'priya' => $priya, 'first' => $first, 'second' => $second] = queueWithTwoWaiting();

    $this->actingAs($priya)->put(route('threads.queue.order', $thread), ['ids' => [$first->id, $first->id]])->assertSessionHasErrors('ids.1');

    foreach ([[$first->id], [$second->id, $first->id, 999999]] as $ids) {
        $this->actingAs($priya)->put(route('threads.queue.order', $thread), ['ids' => $ids])
            ->assertRedirect(route('threads.show', $thread))
            ->assertSessionHas('error', 'The queue changed. Try again.');
    }

    expect(PendingSteeringMessage::query()->orderBy('id')->pluck('id')->all())->toBe([$first->id, $second->id]);
});

it('clears the pause when the last waiting request is removed', function () {
    ['thread' => $thread, 'priya' => $priya, 'first' => $first, 'second' => $second] = queueWithTwoWaiting();
    $this->actingAs($priya)->post(route('threads.stop', $thread))->assertRedirect();

    $this->actingAs($priya)->delete(route('threads.queued-messages.destroy', [$thread, $first->id]))->assertRedirect();
    expect($thread->refresh()->queue_paused_reason)->toBe(QueuePauseReason::Stopped);

    $this->actingAs($priya)->delete(route('threads.queued-messages.destroy', [$thread, $second->id]))->assertRedirect();

    expect($thread->refresh()->queue_paused_reason)->toBeNull()
        ->and($thread->queue_paused_at)->toBeNull();
});

it('refuses resume and reorder to a person who cannot see the thread', function () {
    ['thread' => $thread, 'first' => $first, 'second' => $second] = queueWithTwoWaiting();
    $thread->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => User::factory()->create()->id])->save();
    $outsider = User::factory()->create();

    $this->actingAs($outsider)->post(route('threads.queue.resume', $thread))->assertNotFound();
    $this->actingAs($outsider)->put(route('threads.queue.order', $thread), ['ids' => [$second->id, $first->id]])->assertNotFound();

    expect(PendingSteeringMessage::query()->orderBy('id')->pluck('id')->all())->toBe([$first->id, $second->id]);
});
