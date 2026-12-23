<?php

use App\Enums\TaskRunKind;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Events\TurnFailed;
use App\Jobs\AfterTurn\FinishRunYakTurnJob;
use App\Jobs\PrepareShellUserJob;
use App\Jobs\RetirePersonGhTokensJob;
use App\Listeners\DispatchAfterTurnWork;
use App\Models\Repository;
use App\Models\Thread;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Contracts\Queue\Factory;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';

beforeEach(fn () => Queue::fake());

it('queues the run finisher for an initial and a clarification turn', function (TaskRunKind $kind) {
    [, $run] = endedTurn(kind: $kind);

    (new DispatchAfterTurnWork)->handle(new TurnCompleted($run));

    Queue::assertPushed(FinishRunYakTurnJob::class, fn (FinishRunYakTurnJob $job) => $job->taskRunId === $run->id);
})->with([TaskRunKind::Initial, TaskRunKind::Clarification]);

it('queues one finisher for a repeated event', function () {
    [, $run] = endedTurn();

    (new DispatchAfterTurnWork)->handle(new TurnCompleted($run));
    (new DispatchAfterTurnWork)->handle(new TurnCompleted($run->fresh()));
    (new DispatchAfterTurnWork)->handle(new TurnFailed($run->fresh()));

    Queue::assertPushed(FinishRunYakTurnJob::class, 1);
});

it('queues the finisher through the event dispatcher', function () {
    [, $run] = endedTurn();

    event(new TurnCompleted($run));

    Queue::assertPushed(FinishRunYakTurnJob::class, 1);
});

it('queues nothing for a turn the guard stopped or a person interrupted', function (TurnState $state) {
    [, $run] = endedTurn(state: $state);

    (new DispatchAfterTurnWork)->handle(new TurnFailed($run));

    expect(array_keys(Queue::pushedJobs()))->each->toBeIn([RetirePersonGhTokensJob::class, PrepareShellUserJob::class]);
})->with([TurnState::StoppedByGuard, TurnState::Interrupted]);

it('queues nothing for kinds without a finisher', function (TaskRunKind $kind) {
    [, $run] = endedTurn(kind: $kind);

    (new DispatchAfterTurnWork)->handle(new TurnCompleted($run));

    expect(array_keys(Queue::pushedJobs()))->each->toBeIn([RetirePersonGhTokensJob::class, PrepareShellUserJob::class]);
})->with([TaskRunKind::Review, TaskRunKind::Setup]);

it('keeps the claim after a successful dispatch', function () {
    [, $run] = endedTurn();

    (new DispatchAfterTurnWork)->handle(new TurnCompleted($run));

    expect($run->fresh()->completion_dispatched_at)->not->toBeNull();
});

it('marks that the changes of a turn wait to be saved', function () {
    [, $run] = endedTurn();

    (new DispatchAfterTurnWork)->handle(new TurnCompleted($run));

    expect($run->fresh()->saving_since)->not->toBeNull();
});

it('marks nothing for a turn that has nothing to save', function (array $taskAttributes, array $threadAttributes, TurnState $state) {
    [, $run, $thread] = endedTurn(taskAttributes: $taskAttributes, state: $state);
    $thread->update($threadAttributes);

    (new DispatchAfterTurnWork)->handle($state === TurnState::Failed ? new TurnFailed($run->fresh()) : new TurnCompleted($run->fresh()));

    expect($run->fresh()->completion_dispatched_at)->not->toBeNull()
        ->and($run->fresh()->saving_since)->toBeNull();
})->with([
    'an answer that never pushes' => [['answer_only' => true], [], TurnState::Completed],
    'a thread without a repository' => [[], ['repo' => Thread::UNKNOWN_REPOSITORY], TurnState::Completed],
    'a thread in the workspace' => [[], ['repo' => Repository::WORKSPACE_SLUG], TurnState::Completed],
    'a failed turn' => [[], [], TurnState::Failed],
]);

it('gives the claim back and rethrows when the dispatch fails', function () {
    $queue = Mockery::mock(Illuminate\Contracts\Queue\Queue::class);
    $queue->shouldReceive('push', 'later')->andThrow(new RuntimeException('queue down'));
    $factory = Mockery::mock(Factory::class);
    $factory->shouldReceive('connection')->andReturn($queue);
    Queue::clearResolvedInstances();
    app()->instance(Factory::class, $factory);
    app()->instance('queue', $factory);
    [, $run] = endedTurn();

    expect(fn () => (new DispatchAfterTurnWork)->handle(new TurnCompleted($run)))->toThrow(RuntimeException::class)
        ->and($run->fresh()->completion_dispatched_at)->toBeNull()
        ->and($run->fresh()->saving_since)->toBeNull();
});

it('holds the sandbox awake from dispatch so the turn-end pause leaves it for the finisher', function () {
    [, $run, $thread] = endedTurn();

    (new DispatchAfterTurnWork)->handle(new TurnCompleted($run));
    app(ThreadSandbox::class)->pauseIfIdle($thread->refresh());

    expect($thread->refresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
});

it('releases the hold when the dispatch fails', function () {
    $queue = Mockery::mock(Illuminate\Contracts\Queue\Queue::class);
    $queue->shouldReceive('push', 'later')->andThrow(new RuntimeException('queue down'));
    $factory = Mockery::mock(Factory::class);
    $factory->shouldReceive('connection')->andReturn($queue);
    Queue::clearResolvedInstances();
    app()->instance(Factory::class, $factory);
    app()->instance('queue', $factory);
    [, $run, $thread] = endedTurn();

    expect(fn () => (new DispatchAfterTurnWork)->handle(new TurnCompleted($run)))->toThrow(RuntimeException::class);
    app(ThreadSandbox::class)->pauseIfIdle($thread->refresh());

    expect($thread->refresh()->sandbox_state)->toBe(ThreadSandboxState::Paused);
});
