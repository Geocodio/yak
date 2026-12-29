<?php

use App\Enums\RunnerState;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Events\RunnerExited;
use App\Exceptions\TurnStuck;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\RunnerFailures;
use App\Services\Threads\RunnerRecovery;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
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

it('names what kept a session from starting as the reason the turn failed', function () {
    config(['yak.threads.runner_restart_cap' => 3]);
    [$thread, $run, $commands] = startingRunnerTurn(['restart_count' => 3, 'recorded_cost_usd' => 1.25, 'runner_errors' => [['at' => now()->toIso8601String(), 'error' => RunnerFailures::OUTDATED_RUNNER]]]);
    $commands->shouldNotReceive('startRunner');
    $result = ['type' => 'result', 'subtype' => 'error_during_execution', 'is_error' => true, 'num_turns' => 0, 'errors' => ['No conversation found with session ID: s-1'], 'startup_failure_reason' => 'resume_target_not_found'];

    foreach ([['type' => 'runner', 'event' => 'started'], $result, $result] as $index => $line) {
        app(ThreadDriver::class)->handle(app(BrokerStreams::class)->pushOut('threads:' . $thread->id, 9, 41 + $index, $line));
    }
    startingBrokerLine($thread, 9, 44, ['type' => 'broker.runner_exited', 'generation' => 9, 'exit_code' => 1]);

    expect($run->refresh()->turn_state)->toBe(TurnState::Failed)
        ->and($run->runner_failure['category'])->toBe('runner_error')
        ->and($run->runner_failure['summary'])->toContain('No conversation found with session ID: s-1');

    $agentResult = TurnResult::toAgentRunResult($run);

    expect($agentResult->failureMessage())->toContain('No conversation found with session ID: s-1')
        ->and($agentResult->stop()->summary)->toBe($run->runner_failure['summary'])
        ->and($agentResult->costUsd)->toBe(1.25);
});

it('recovers a thread left starting by a runner whose exit was never applied', function () {
    [$thread, $run, $commands] = startingRunnerTurn();
    $thread->forceFill([
        'applied_generation' => 9,
        'runner_started_at' => now()->subHours(2),
        'runner_restart_at' => now()->subHours(2),
        'last_activity_at' => now()->subHours(2),
    ])->save();
    $commands->shouldReceive('kill', 'startRunner', 'turn')->once();

    app(RunnerRecovery::class)->recoverDue();

    expect($run->refresh()->restart_count)->toBe(2);
});

it('recovers a thread left starting before start times were recorded', function () {
    [$thread, $run, $commands] = startingRunnerTurn();
    $thread->forceFill(['runner_started_at' => null, 'runner_restart_at' => null])->save();
    $commands->shouldReceive('kill', 'startRunner', 'turn')->once();

    app(RunnerRecovery::class)->recoverDue();

    expect($run->refresh()->restart_count)->toBe(2);
});

it('lets a stuck start with no running turn wait for the next turn', function () {
    [$thread, $run, $commands] = startingRunnerTurn();
    $run->forceFill(['turn_state' => TurnState::Completed])->save();
    $thread->forceFill(['runner_started_at' => now()->subHours(2)])->save();
    $commands->shouldReceive('revokePlaceholder')->once();
    $commands->shouldNotReceive('startRunner');

    app(RunnerRecovery::class)->recoverDue();

    expect($thread->refresh()->runner_state)->toBe(RunnerState::None);
});

it('leaves a start that is still within its time alone', function () {
    [$thread, $run, $commands] = startingRunnerTurn();
    $commands->shouldNotReceive('startRunner');
    $this->travel((int) config('yak.threads.runner_start_timeout_seconds') - 10)->seconds();

    app(RunnerRecovery::class)->recoverDue();

    expect($thread->refresh()->runner_state)->toBe(RunnerState::Starting)
        ->and($run->refresh()->restart_count)->toBe(1);
});

it('tells Claude to carry on when the restarted runner already has the prompt in its session', function () {
    [$thread, $run, $commands] = startingRunnerTurn();
    $thread->forceFill(['runner_generation' => 9, 'runner_state' => RunnerState::Busy, 'applied_generation' => 9])->save();
    ThreadTurns::trackUuid($run, (string) $run->prompt_uuid);
    $commands->shouldReceive('turn')->once()->with(Mockery::any(), Mockery::type('string'), RunnerRecovery::CONTINUATION_TEXT);
    $line = ['type' => 'command_lifecycle', 'command_uuid' => $run->prompt_uuid, 'state' => 'completed'];

    app(ThreadDriver::class)->handle(app(BrokerStreams::class)->pushOut('threads:' . $thread->id, 9, 41, $line));
    app(ThreadDriver::class)->handle(app(BrokerStreams::class)->pushOut('threads:' . $thread->id, 9, 42, $line));

    $continuation = ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('intent', RunnerRecovery::INTENT)->sole();

    expect($run->refresh()->agent_started_at)->not->toBeNull()
        ->and($run->turn_state)->toBe(TurnState::Running)
        ->and(ThreadTurns::trackerFor($run)->state()['uuids'])->toBe([$run->prompt_uuid => 'completed', $continuation->uuid => 'sent']);
});

it('records the start of the turn when Claude starts on the message to carry on instead of the prompt', function () {
    [$thread, $run, $commands] = startingRunnerTurn();
    $thread->forceFill(['runner_generation' => 9, 'runner_state' => RunnerState::Busy, 'applied_generation' => 9])->save();
    $commands->shouldReceive('turn')->once();
    $uuid = app(RunnerRecovery::class)->sendContinuation($thread, $run);
    ThreadTurns::trackUuid($run, $uuid);

    app(ThreadDriver::class)->handle(app(BrokerStreams::class)->pushOut('threads:' . $thread->id, 9, 41, ['type' => 'command_lifecycle', 'command_uuid' => $uuid, 'state' => 'started']));

    expect($run->refresh()->agent_started_at)->not->toBeNull();
});

it('raises an alarm when a runner never says it started', function () {
    Exceptions::fake();
    [$thread, , $commands] = startingRunnerTurn();
    $thread->forceFill(['runner_started_at' => now()->subHour(), 'runner_restart_at' => null])->save();
    $commands->shouldReceive('kill', 'startRunner', 'turn')->once();

    app(RunnerRecovery::class)->recoverDue();

    Exceptions::assertReported(TurnStuck::class);
});

it('delivers the runner again and names the reason when the sandbox holds one that refuses the start line', function () {
    [$thread, $run, $commands] = startingRunnerTurn();
    $thread->forceFill(['sandbox_container' => 'yak-thread-1'])->save();
    Cache::put('runner-delivery:yak-thread-1', 'deps:src');
    $commands->shouldReceive('kill', 'startRunner', 'turn')->once();

    startingBrokerLine($thread, 9, 41, ['type' => 'broker.runner_exited', 'generation' => 9, 'exit_code' => 2]);

    expect(Cache::has('runner-delivery:yak-thread-1'))->toBeFalse()
        ->and($run->refresh()->runner_errors[0]['error'])->toBe(RunnerFailures::OUTDATED_RUNNER)
        ->and(app(RunnerFailures::class)->describe($run)['category'])->toBe('runner_outdated');
});

it('records the runner that says it holds steps, and forgets the proof for one that does not', function (array $line, ?int $proven) {
    [$thread] = startingRunnerTurn();
    $thread->forceFill(['runner_holds_generation' => 7])->save();

    app(ThreadDriver::class)->handle(app(BrokerStreams::class)->pushOut('threads:' . $thread->id, 9, 41, ['type' => 'runner', 'event' => 'started', 'pid' => 1, ...$line]));

    expect($thread->refresh()->runner_generation)->toBe(9)->and($thread->runner_holds_generation)->toBe($proven);
})->with(['holds steps' => [['holdsSteps' => true], 9], 'older runner' => [[], null]]);
