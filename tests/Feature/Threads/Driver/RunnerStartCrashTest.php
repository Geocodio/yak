<?php

use App\Enums\RunnerState;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Events\RunnerExited;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\RunnerRecovery;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadDriver;
use Illuminate\Support\Facades\Event;
use Mockery\MockInterface;

require_once __DIR__ . '/../../../Support/ThreadTurnHelpers.php';

/**
 * A running turn whose runner was confirmed at generation 7 and whose restart is unconfirmed: the
 * thread is starting and the broker has already moved on to generation 8.
 *
 * @param  array<string, mixed>  $runAttributes
 * @return array{0: Thread, 1: TaskRun, 2: MockInterface}
 */
function startingRunnerTurn(array $runAttributes = []): array
{
    [$thread, $run] = runningTurnFor(['prompt_uuid' => '00000000-0000-4000-8000-000000000002', 'prompt' => 'Do the thing', 'restart_count' => 1, ...$runAttributes]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'uuid' => '00000000-0000-4000-8000-000000000002', 'state' => TurnMessageState::Sent]);
    $thread->forceFill([
        'runner_generation' => 7,
        'runner_state' => RunnerState::Starting,
        'runner_started_at' => now(),
        'applied_generation' => 8,
        'applied_sequence' => 40,
    ])->save();

    $commands = Mockery::mock(ThreadCommands::class);
    $commands->shouldReceive('revokePlaceholder')->byDefault();
    app()->instance(ThreadCommands::class, $commands);

    return [$thread, $run, $commands];
}

/**
 * @param  array<string, mixed>  $line
 */
function startingBrokerLine(Thread $thread, int $generation, int $sequence, array $line): void
{
    app(ThreadDriver::class)->handle(app(BrokerStreams::class)->pushOut('threads:' . $thread->id, $generation, $sequence, $line, fromBroker: true));
}

it('recovers when the runner it is starting exits before it says started', function () {
    Event::fake([RunnerExited::class]);
    [$thread, $run, $commands] = startingRunnerTurn();
    $commands->shouldReceive('kill', 'startRunner', 'turn')->once();

    startingBrokerLine($thread, 9, 41, ['type' => 'broker.runner_exited', 'generation' => 9, 'exit_code' => 1]);

    expect($run->refresh()->restart_count)->toBe(2)
        ->and($thread->refresh()->runner_generation)->toBe(9);
    Event::assertDispatchedTimes(RunnerExited::class, 1);
});

it('recovers when the broker refuses the start it is waiting on', function () {
    [$thread, $run, $commands] = startingRunnerTurn();
    $commands->shouldReceive('kill', 'startRunner', 'turn')->once();

    startingBrokerLine($thread, 9, 41, ['type' => 'broker.start_refused', 'reason' => 'restart_cap', 'generation' => 9]);

    expect($run->refresh()->restart_count)->toBe(2)
        ->and($thread->refresh()->runner_generation)->toBe(9);
});

it('ignores the exit of an older runner while a new one starts', function (int $generation) {
    Event::fake([RunnerExited::class]);
    [$thread, $run, $commands] = startingRunnerTurn();
    $thread->forceFill(['applied_generation' => 5, 'applied_sequence' => 1])->save();
    $commands->shouldNotReceive('startRunner');
    $commands->shouldNotReceive('revokePlaceholder');

    startingBrokerLine($thread, $generation, 41, ['type' => 'broker.runner_exited', 'generation' => $generation, 'exit_code' => 143]);

    expect($thread->refresh()->runner_state)->toBe(RunnerState::Starting)
        ->and($thread->runner_generation)->toBe(7)
        ->and($run->refresh()->restart_count)->toBe(1);
    Event::assertNotDispatched(RunnerExited::class);
})->with([6, 7]);

it('fails the turn and releases the lock once a starting runner keeps crashing past the cap', function () {
    config(['yak.threads.runner_restart_cap' => 3]);
    [$thread, $run, $commands] = startingRunnerTurn(['restart_count' => 3]);
    $commands->shouldNotReceive('startRunner');

    startingBrokerLine($thread, 9, 41, ['type' => 'broker.runner_exited', 'generation' => 9, 'exit_code' => 1]);

    expect($run->refresh()->turn_state)->toBe(TurnState::Failed)
        ->and($thread->refresh()->runner_state)->toBe(RunnerState::None)
        ->and($thread->lock_holder)->toBe(ThreadLockHolder::None);
});
