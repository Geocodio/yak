<?php

use App\Enums\QueuePauseReason;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Models\PendingSteeringMessage;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadQueue;
use App\Services\Threads\ThreadTurns;

require_once __DIR__ . '/QueueRewriteHelpers.php';

/**
 * Jonas and then Sam wait behind a running turn.
 */
function queueRewriteTwoWaiting(bool $shared = true): array
{
    $sent = [];
    queueRewriteFakes($sent);
    [$thread, $run, $task] = queueRewriteThread(shared: $shared);
    [$jonas, $sam] = [queueRewritePerson('Jonas Lund'), queueRewritePerson('Sam Example')];
    $first = queueRewriteMessage($task, 'Rename the helper', $jonas);
    $second = queueRewriteMessage($task, 'Update the readme', $sam);

    return compact('thread', 'run', 'task', 'jonas', 'sam', 'first', 'second');
}

it('pauses the queue under the stopper on Stop, and Resume starts the oldest request for its writer', function () {
    ['thread' => $thread, 'run' => $run, 'jonas' => $jonas, 'sam' => $sam, 'second' => $second] = queueRewriteTwoWaiting();

    $this->actingAs($sam)->post(route('threads.stop', $thread))->assertRedirect();
    queueRewriteEnd($run, TurnState::Interrupted);

    expect($thread->refresh()->queue_paused_reason)->toBe(QueuePauseReason::Stopped)
        ->and($thread->queue_paused_by_user_id)->toBe($sam->id)
        ->and($thread->queue_paused_at->toDateTimeString())->toBe(now()->toDateTimeString())
        ->and(queueRewriteRunsAfter($run))->toBe([]);

    // Sam presses Resume, and the turn is still for Jonas, who wrote the request.
    $this->actingAs($sam)->post(route('threads.queue.resume', $thread))->assertRedirect(route('threads.show', $thread));

    $started = queueRewriteRunsAfter($run);
    $resumed = collect(queueRewriteActions($thread))->firstWhere('kind', 'queue.resumed');

    expect($started)->toHaveCount(1)
        ->and($started[0]->driver_user_id)->toBe($jonas->id)
        ->and($started[0]->prompt)->toBe("[Yak: request from Jonas Lund]\n\nRename the helper")
        ->and($thread->refresh()->queue_paused_reason)->toBeNull()
        ->and($thread->queue_paused_by_user_id)->toBeNull()
        ->and($thread->queue_paused_at)->toBeNull()
        ->and($resumed['actor']['name'])->toBe('Sam Example')
        ->and(queueRewriteWaiting($thread))->toBe([$second->id]);

    // A second click while that turn runs starts nothing and records nothing.
    $this->actingAs($sam)->post(route('threads.queue.resume', $thread))->assertRedirect(route('threads.show', $thread));

    expect(queueRewriteRunsAfter($run))->toHaveCount(1)
        ->and(collect(queueRewriteActions($thread))->where('kind', 'queue.resumed'))->toHaveCount(1)
        ->and(queueRewriteWaiting($thread))->toBe([$second->id]);
});

it('pauses the queue with no person when a guard stops the turn', function () {
    ['thread' => $thread, 'run' => $run] = queueRewriteTwoWaiting();

    $this->travel(241)->minutes();
    app(ThreadDriver::class)->tick();

    expect($run->refresh()->turn_state)->toBe(TurnState::StoppedByGuard)
        ->and($thread->refresh()->queue_paused_reason)->toBe(QueuePauseReason::Failed)
        ->and($thread->queue_paused_by_user_id)->toBeNull()
        ->and(queueRewriteRunsAfter($run))->toBe([]);
});

it('stores a pause only when a request waits in a thread with shared work, and keeps the first reason', function () {
    ['thread' => $thread, 'jonas' => $jonas, 'sam' => $sam, 'first' => $first, 'second' => $second] = queueRewriteTwoWaiting(shared: false);
    $queue = app(ThreadQueue::class);

    expect($queue->pause($thread, QueuePauseReason::Stopped, $jonas))->toBeFalse()
        ->and($thread->refresh()->queue_paused_reason)->toBeNull();

    $thread->forceFill(['shared_work_started_at' => now()])->save();

    expect($queue->pause($thread, QueuePauseReason::Stopped, $jonas))->toBeTrue()
        ->and($queue->pause($thread, QueuePauseReason::Failed, $sam))->toBeTrue()
        ->and($thread->refresh()->queue_paused_reason)->toBe(QueuePauseReason::Stopped)
        ->and($thread->queue_paused_by_user_id)->toBe($jonas->id);

    PendingSteeringMessage::query()->delete();
    $thread->forceFill(['queue_paused_reason' => null, 'queue_paused_by_user_id' => null])->save();

    expect($queue->pause($thread, QueuePauseReason::Stopped, $jonas))->toBeFalse();
});

it('stores no pause and no action when a person alone stops and resumes, and still starts the request', function () {
    ['thread' => $thread, 'run' => $run, 'jonas' => $jonas] = queueRewriteTwoWaiting(shared: false);

    $this->actingAs($jonas)->post(route('threads.stop', $thread))->assertRedirect();
    queueRewriteEnd($run, TurnState::Interrupted);

    expect($thread->refresh()->queue_paused_reason)->toBeNull()
        ->and($thread->queue_paused_at)->toBeNull();

    $this->actingAs($jonas)->post(route('threads.queue.resume', $thread))->assertRedirect();

    expect(queueRewriteRunsAfter($run))->toHaveCount(1)
        ->and(queueRewriteActions($thread))->toBe([]);
});

it('runs a direct message sent after a stop alone, and Resume waits for it to finish', function () {
    ['thread' => $thread, 'run' => $run, 'task' => $task, 'jonas' => $jonas, 'sam' => $sam, 'first' => $first, 'second' => $second] = queueRewriteTwoWaiting();
    $this->actingAs($sam)->post(route('threads.stop', $thread))->assertRedirect();
    queueRewriteEnd($run, TurnState::Interrupted);

    $direct = app(ThreadTurns::class)->start($task, 'Try the other approach', $sam, null);
    $this->actingAs($jonas)->post(route('threads.queue.resume', $thread))->assertRedirect();

    expect($direct->prompt)->not->toContain('Rename the helper')
        ->and(queueRewriteRunsAfter($run))->toHaveCount(1)
        ->and(queueRewriteWaiting($thread))->toBe([$first->id, $second->id])
        ->and(array_column(queueRewriteActions($thread), 'kind'))->toContain('turn.stopped')
        ->and(array_column(queueRewriteActions($thread), 'kind'))->toContain('queue.resumed');

    app(QueuedMessageRunner::class)->afterTurn(queueRewriteEnd($direct));

    expect(queueRewriteRunsAfter($direct))->toHaveCount(1)
        ->and(queueRewriteRunsAfter($direct)[0]->driver_user_id)->toBe($jonas->id);
});

it('keeps a pause for an open decision until the decision is answered', function () {
    ['thread' => $thread, 'run' => $run, 'jonas' => $jonas] = queueRewriteTwoWaiting();
    queueRewriteEnd($run);
    $thread->forceFill(['queue_paused_reason' => QueuePauseReason::Decision, 'queue_paused_at' => now()])->save();

    $this->actingAs($jonas)->post(route('threads.queue.resume', $thread))->assertSessionHas('error');
    PendingSteeringMessage::query()->delete();
    app(ThreadQueue::class)->clearWhenNothingWaits($thread);

    expect(queueRewriteRunsAfter($run))->toBe([])
        ->and($thread->refresh()->queue_paused_reason)->toBe(QueuePauseReason::Decision);

    app(ThreadQueue::class)->liftDecisionPauseLocked($thread);

    expect($thread->refresh()->queue_paused_reason)->toBeNull();

    $thread->forceFill(['queue_paused_reason' => QueuePauseReason::Stopped])->save();
    app(ThreadQueue::class)->liftDecisionPauseLocked($thread);

    expect($thread->refresh()->queue_paused_reason)->toBe(QueuePauseReason::Stopped);
});

it('reorders the waiting requests and records whose request moved up', function () {
    ['thread' => $thread, 'jonas' => $jonas, 'first' => $first, 'second' => $second] = queueRewriteTwoWaiting();

    $this->actingAs($jonas)->put(route('threads.queue.order', $thread), ['ids' => [$second->id, $first->id]])->assertRedirect(route('threads.show', $thread));

    $moved = queueRewriteActions($thread)[0];

    expect(queueRewriteWaiting($thread))->toBe([$second->id, $first->id])
        ->and([$second->fresh()->position, $first->fresh()->position])->toBe([1, 2])
        ->and($moved['kind'])->toBe('queue.reordered')
        ->and($moved['actor']['name'])->toBe('Jonas Lund')
        ->and($moved['forPerson']['name'])->toBe('Sam Example');
});

it('names no other person when someone moves their own request up, and records nothing for the same order', function () {
    ['thread' => $thread, 'sam' => $sam, 'first' => $first, 'second' => $second] = queueRewriteTwoWaiting();

    $this->actingAs($sam)->put(route('threads.queue.order', $thread), ['ids' => [$first->id, $second->id]])->assertRedirect();

    expect(queueRewriteActions($thread))->toBe([]);

    $this->actingAs($sam)->put(route('threads.queue.order', $thread), ['ids' => [$second->id, $first->id]])->assertRedirect();

    expect(queueRewriteActions($thread))->toHaveCount(1)
        ->and(queueRewriteActions($thread)[0]['forPerson'])->toBeNull();
});

it('refuses an order that no longer matches the waiting requests and changes nothing', function (Closure $ids) {
    ['thread' => $thread, 'jonas' => $jonas, 'first' => $first, 'second' => $second] = queueRewriteTwoWaiting();

    $this->actingAs($jonas)->put(route('threads.queue.order', $thread), ['ids' => $ids($first->id, $second->id)])
        ->assertRedirect(route('threads.show', $thread))
        ->assertSessionHas('error', ThreadQueue::QUEUE_CHANGED_SENTENCE);

    expect(queueRewriteWaiting($thread))->toBe([$first->id, $second->id])
        ->and($first->fresh()->position)->toBeNull();
})->with([
    'one was left out' => [fn (int $first, int $second): array => [$second]],
    'one is gone' => [fn (int $first, int $second): array => [$second, $first, $second + 1000]],
]);

it('refuses an order that names a request twice or names none', function (Closure $ids, string $field) {
    ['thread' => $thread, 'jonas' => $jonas, 'first' => $first] = queueRewriteTwoWaiting();

    $this->actingAs($jonas)->put(route('threads.queue.order', $thread), ['ids' => $ids($first->id)])->assertSessionHasErrors($field);

    expect($first->fresh()->position)->toBeNull();
})->with([
    'twice' => [fn (int $first): array => [$first, $first], 'ids.0'],
    'none' => [fn (int $first): array => [], 'ids'],
]);

it('refuses resume and reorder on a closed thread', function () {
    ['thread' => $thread, 'run' => $run, 'jonas' => $jonas, 'first' => $first, 'second' => $second] = queueRewriteTwoWaiting();
    queueRewriteEnd($run);
    $thread->forceFill(['status' => ThreadStatus::Closed, 'queue_paused_reason' => QueuePauseReason::Stopped, 'queue_paused_at' => now()])->save();

    $this->actingAs($jonas)->post(route('threads.queue.resume', $thread))->assertSessionHas('error');
    $this->flushSession();
    $this->actingAs($jonas)->put(route('threads.queue.order', $thread), ['ids' => [$second->id, $first->id]])->assertSessionHas('error');

    expect($thread->refresh()->queue_paused_reason)->toBe(QueuePauseReason::Stopped)
        ->and($first->fresh()->position)->toBeNull()
        ->and(queueRewriteRunsAfter($run))->toBe([]);
});
