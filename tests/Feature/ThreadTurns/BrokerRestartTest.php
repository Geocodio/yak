<?php

use App\DataTransferObjects\ClarificationQuestion;
use App\DataTransferObjects\StreamEntry;
use App\Enums\RunnerState;
use App\Enums\TaskStatus;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Exceptions\TurnStuck;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadAgent;
use App\Models\ThreadTurnMessage;
use App\Models\YakTask;
use App\Services\Threads\RunnerRecovery;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadTurns;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Exceptions;
use Mockery\MockInterface;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';

const BROKER_RESTART_PROMPT = '00000000-0000-4000-8000-000000000002';

/**
 * A turn that was restarted once and whose new runner has not said it started.
 *
 * @return array{0: Thread, 1: TaskRun, 2: MockInterface}
 */
function turnStartingAfterBrokerRestart(): array
{
    test()->travelTo(CarbonImmutable::parse('2027-01-01 12:00:10'));
    [$thread, $run] = runningTurnFor(['prompt_uuid' => BROKER_RESTART_PROMPT, 'prompt' => 'Do the thing', 'restart_count' => 1, 'agent_started_at' => now()]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'uuid' => BROKER_RESTART_PROMPT, 'state' => TurnMessageState::Sent]);
    ThreadTurns::trackUuid($run, BROKER_RESTART_PROMPT);
    $thread->forceFill(['runner_state' => RunnerState::Starting, 'runner_started_at' => now(), 'runner_restart_at' => now()->addSeconds(2), 'last_activity_at' => now()])->save();

    $commands = Mockery::mock(ThreadCommands::class);
    // Like the real one, a start leaves the thread starting.
    $commands->shouldReceive('startRunner')->andReturnUsing(fn (Thread $started) => $started->forceFill(['runner_state' => RunnerState::Starting, 'runner_started_at' => now()])->save())->byDefault();
    $commands->shouldReceive('kill', 'turn', 'revokePlaceholder')->byDefault();
    app()->instance(ThreadCommands::class, $commands);
    // One driver lives through the test, like the process that runs it.
    app()->instance(ThreadDriver::class, app(ThreadDriver::class));

    return [$thread, $run, $commands];
}

/**
 * @param  array<string, mixed>  $line
 */
function afterBrokerRestart(Thread $thread, int $generation, array $line, bool $fromBroker = false, ?CarbonImmutable $at = null): void
{
    static $sequence = 100;

    app(ThreadDriver::class)->handle(new StreamEntry("threads:{$thread->id}", ($at ?? CarbonImmutable::now())->getTimestampMs() . '-0', $generation, ++$sequence, $line, $fromBroker));
}

/**
 * @return array<string, mixed>
 */
function refusedByProxy(): array
{
    return ['type' => 'result', 'subtype' => 'success', 'is_error' => true, 'api_error_status' => 403, 'session_id' => 'session-1'];
}

it('keeps a runner that was sent to the new broker when the restart line before it is read later', function () {
    [$thread, $run, $commands] = turnStartingAfterBrokerRestart();
    $commands->shouldNotReceive('revokePlaceholder');
    $commands->shouldNotReceive('startRunner');

    afterBrokerRestart($thread, 5, ['type' => 'broker.restarted'], fromBroker: true, at: CarbonImmutable::now()->subSeconds(3));

    expect($thread->refresh()->runner_state)->toBe(RunnerState::Starting)
        ->and($run->refresh()->restart_count)->toBe(1);
});

it('starts a runner again that the restarted broker never got', function () {
    [$thread, $run] = turnStartingAfterBrokerRestart();

    $this->travel(3)->seconds();
    afterBrokerRestart($thread, 5, ['type' => 'broker.restarted'], fromBroker: true);

    expect($thread->refresh()->runner_state)->toBe(RunnerState::Starting)
        ->and($run->refresh()->restart_count)->toBe(2);
});

it('leaves the placeholder of a starting runner alone when the line of an older one counts as its end', function (array $line) {
    [$thread, $run, $commands] = turnStartingAfterBrokerRestart();
    $commands->shouldNotReceive('revokePlaceholder');
    $commands->shouldNotReceive('startRunner');

    afterBrokerRestart($thread, 5, $line, fromBroker: true);
    afterBrokerRestart($thread, 6, ['type' => 'runner', 'event' => 'started']);

    expect($thread->refresh()->runner_state)->toBe(RunnerState::Busy)
        ->and($run->refresh()->restart_count)->toBe(1);
})->with([
    'the exit of a runner that never said started' => [['type' => 'broker.runner_exited', 'generation' => 5, 'exit_code' => 143]],
    'a broker restart in the same second' => [['type' => 'broker.restarted']],
]);

it('revokes the placeholder when the turn ends with the lost runner', function (array $line) {
    [$thread, $run, $commands] = turnStartingAfterBrokerRestart();
    $run->forceFill(['restart_count' => 3])->save();
    $commands->shouldReceive('revokePlaceholder')->once();

    afterBrokerRestart($thread, 5, $line, fromBroker: true);

    expect($run->refresh()->turn_state)->toBe(TurnState::Failed);
})->with([
    'the runner exits' => [['type' => 'broker.runner_exited', 'generation' => 5, 'exit_code' => 1]],
    'the broker restarts' => [['type' => 'broker.restarted']],
]);

it('still restarts a refused turn when an older start comes up during the backoff', function () {
    [$thread, $run] = turnStartingAfterBrokerRestart();
    afterBrokerRestart($thread, 5, ['type' => 'runner', 'event' => 'started']);
    afterBrokerRestart($thread, 5, refusedByProxy());
    afterBrokerRestart($thread, 6, ['type' => 'runner', 'event' => 'started']);
    afterBrokerRestart($thread, 6, refusedByProxy());

    expect($thread->refresh()->runner_state)->toBe(RunnerState::None);

    $this->travel(3)->seconds();
    app(ThreadDriver::class)->tick();
    expect($run->refresh()->restart_count)->toBe(2);

    afterBrokerRestart($thread, 7, ['type' => 'runner', 'event' => 'started']);
    afterBrokerRestart($thread, 7, refusedByProxy());
    expect($run->refresh()->turn_state)->toBe(TurnState::Failed);
});

it('does not take the exit of an older start for that of the last restart', function () {
    [$thread, $run, $commands] = turnStartingAfterBrokerRestart();
    $run->forceFill(['restart_count' => 2])->save();
    afterBrokerRestart($thread, 5, ['type' => 'runner', 'event' => 'started']);
    afterBrokerRestart($thread, 5, refusedByProxy());
    $commands->shouldReceive('kill')->twice();
    afterBrokerRestart($thread, 6, ['type' => 'runner', 'event' => 'started']);

    $this->travel(3)->seconds();
    app(ThreadDriver::class)->tick();
    afterBrokerRestart($thread, 6, ['type' => 'broker.runner_exited', 'generation' => 6, 'exit_code' => 143], fromBroker: true);

    expect($run->refresh()->only('turn_state', 'restart_count'))->toBe(['turn_state' => TurnState::Running, 'restart_count' => 3])
        ->and($thread->refresh()->runner_state)->toBe(RunnerState::Starting);
});

it('does not count a late refusal of an ignored runner against the restart that replaced it', function () {
    [$thread, $run] = turnStartingAfterBrokerRestart();
    afterBrokerRestart($thread, 5, ['type' => 'runner', 'event' => 'started']);
    afterBrokerRestart($thread, 5, refusedByProxy());
    afterBrokerRestart($thread, 6, ['type' => 'runner', 'event' => 'started']);
    $this->travel(3)->seconds();
    app(ThreadDriver::class)->tick();

    afterBrokerRestart($thread, 6, refusedByProxy());

    expect($run->refresh()->only('turn_state', 'restart_count'))->toBe(['turn_state' => TurnState::Running, 'restart_count' => 2])
        ->and($thread->refresh()->runner_state)->toBe(RunnerState::Starting);
});

it('does not wait for a continuation that a later restart replaced', function () {
    [$thread, $run] = turnStartingAfterBrokerRestart();
    ThreadTurnMessage::query()->where('uuid', BROKER_RESTART_PROMPT)->update(['state' => TurnMessageState::Cancelled]);
    $tracker = ThreadTurns::trackerFor($run);
    $tracker->apply(['type' => 'command_lifecycle', 'command_uuid' => BROKER_RESTART_PROMPT, 'state' => 'cancelled'], CarbonImmutable::now());
    $run->forceFill(['tracker_state' => json_encode($tracker->state())])->save();
    $recovery = app(RunnerRecovery::class);
    $thread->forceFill(['runner_restart_at' => null]);

    $recovery->recover($thread);
    $this->travel(10)->seconds();
    $recovery->recover($thread);
    $thread->save();

    $continuations = ThreadTurnMessage::query()->where('intent', RunnerRecovery::INTENT)->orderBy('id')->get();
    expect($continuations->pluck('state')->all())->toBe([TurnMessageState::Cancelled, TurnMessageState::Sent]);

    afterBrokerRestart($thread, 7, ['type' => 'runner', 'event' => 'started']);
    afterBrokerRestart($thread, 7, ['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'session_id' => 'session-1']);
    afterBrokerRestart($thread, 7, ['type' => 'command_lifecycle', 'command_uuid' => $continuations[1]->uuid, 'state' => 'completed']);
    $this->travel(31)->seconds();
    app(ThreadDriver::class)->tick();

    expect($run->refresh()->turn_state)->toBe(TurnState::Completed);
});

it('ends a turn whose background command died with the lost runner', function () {
    [$thread, $run] = turnStartingAfterBrokerRestart();
    afterBrokerRestart($thread, 5, ['type' => 'runner', 'event' => 'started']);
    afterBrokerRestart($thread, 5, ['type' => 'system', 'subtype' => 'background_tasks_changed', 'tasks' => [['task_id' => 'b1', 'task_type' => 'local_bash'], ['task_id' => 'a1', 'task_type' => 'local_agent']]]);
    $this->travel(3)->seconds();
    afterBrokerRestart($thread, 6, ['type' => 'broker.restarted'], fromBroker: true);
    expect($run->refresh()->restart_count)->toBe(2)
        ->and(ThreadTurns::trackerFor($run)->hasOpenWork())->toBeFalse();

    afterBrokerRestart($thread, 7, ['type' => 'runner', 'event' => 'started']);
    afterBrokerRestart($thread, 7, ['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'session_id' => 'session-1']);
    afterBrokerRestart($thread, 7, ['type' => 'command_lifecycle', 'command_uuid' => BROKER_RESTART_PROMPT, 'state' => 'completed']);
    $this->travel(31)->seconds();
    app(ThreadDriver::class)->tick();

    expect($run->refresh()->turn_state)->toBe(TurnState::Completed);
});

/**
 * A turn whose runner works, last heard of sixteen minutes ago.
 *
 * @param  list<array<string, mixed>>  $lines  what it said before it went silent
 * @return array{0: Thread, 1: TaskRun, 2: MockInterface}
 */
function silentTurn(array $lines = []): array
{
    [$thread, $run, $commands] = turnStartingAfterBrokerRestart();
    afterBrokerRestart($thread, 5, ['type' => 'runner', 'event' => 'started']);

    foreach ($lines as $line) {
        afterBrokerRestart($thread, 5, $line);
    }

    test()->travel(16)->minutes();

    return [$thread, $run, $commands];
}

it('restarts and reports a turn that says nothing and works on nothing', function () {
    Exceptions::fake();
    [$thread, $run] = silentTurn([['type' => 'result', 'subtype' => 'error_during_execution', 'is_error' => true, 'session_id' => 'session-1']]);

    app(ThreadDriver::class)->tick();
    $this->travel(3)->seconds();
    app(ThreadDriver::class)->tick();

    expect($run->refresh()->restart_count)->toBe(2)
        ->and($thread->refresh()->runner_state)->toBe(RunnerState::Starting);
    expect(array_filter(Exceptions::reported(), fn (Throwable $exception): bool => $exception instanceof TurnStuck))->toHaveCount(1);
});

it('fails a silent turn that has no restarts left and ends its runner', function () {
    [, $run, $commands] = silentTurn();
    $run->forceFill(['restart_count' => 3])->save();
    $commands->shouldReceive('kill')->once();
    $commands->shouldNotReceive('startRunner');

    app(ThreadDriver::class)->tick();

    expect($run->refresh()->turn_state)->toBe(TurnState::Failed);
});

it('leaves a silent turn alone while something is still at work or the wait is meant', function (array $lines, ?Closure $change = null) {
    [$thread, $run, $commands] = silentTurn($lines);
    $change === null || $change($thread, $run);
    $commands->shouldNotReceive('startRunner');

    app(ThreadDriver::class)->tick();

    expect($run->refresh()->restart_count)->toBe(1)
        ->and($run->turn_state)->toBe(TurnState::Running);
})->with([
    'a tool call' => [[['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'id' => 'tool-1', 'name' => 'Bash', 'input' => []]]]]]],
    'a background command' => [[['type' => 'system', 'subtype' => 'background_tasks_changed', 'tasks' => [['task_id' => 'b1', 'task_type' => 'local_bash']]]]],
    'an agent' => [[], fn (Thread $thread) => ThreadAgent::factory()->create(['thread_id' => $thread->id])],
    'a wait for Claude' => [[], fn (Thread $thread, TaskRun $run) => $run->forceFill(['claude_wait' => ['cause' => 'overloaded', 'since' => now()->toIso8601String(), 'waits' => 1, 'retryAt' => now()->addMinutes(20)->toIso8601String()]])->save()],
    'an open question' => [[], fn (Thread $thread, TaskRun $run) => $run->task->recordClarificationRound([new ClarificationQuestion('rows', 'Rows', 'Include archived rows?', [['label' => 'Yes', 'description' => ''], ['label' => 'No', 'description' => '']])], '', ['live' => true, 'runner_question_id' => 'rq-1'])],
    'a held step' => [[], fn (Thread $thread) => StepHold::factory()->create(['thread_id' => $thread->id])],
    'a turn Claude only just began' => [[], fn (Thread $thread, TaskRun $run) => $run->forceFill(['agent_started_at' => now()])->save()],
]);

it('gives the runner that starts after a wait for Claude its time', function () {
    [$thread, $run, $commands] = silentTurn();
    $run->forceFill(['claude_wait' => ['cause' => 'overloaded', 'since' => now()->subMinutes(16)->toIso8601String(), 'waits' => 3, 'retryAt' => now()->toIso8601String()]])->save();
    $thread->refresh()->forceFill(['runner_state' => RunnerState::None, 'runner_restart_at' => now()])->save();
    $commands->shouldReceive('kill')->once();

    app(ThreadDriver::class)->tick();
    $this->travel(1)->seconds();
    app(ThreadDriver::class)->tick();

    expect($thread->refresh()->runner_state)->toBe(RunnerState::Starting)
        ->and($run->refresh()->restart_count)->toBe(1);
});

it('does not take the time that no driver was running for silence', function () {
    [$thread, $run, $commands] = silentTurn();
    app()->forgetInstance(ThreadDriver::class);
    $commands->shouldNotReceive('startRunner');

    app(ThreadDriver::class)->tick();

    expect($run->refresh()->restart_count)->toBe(1)
        ->and($thread->refresh()->runner_state)->toBe(RunnerState::Busy);
});

it('keeps the task of a restarted silent turn from being reaped as orphaned', function () {
    [, $run] = silentTurn();
    YakTask::query()->whereKey($run->yak_task_id)->update(['status' => TaskStatus::Running, 'updated_at' => now()->subMinutes(16)]);

    app(ThreadDriver::class)->tick();
    $this->artisan('yak:reap-orphaned-tasks')->assertSuccessful();

    expect($run->task->refresh()->status)->toBe(TaskStatus::Running)
        ->and($run->refresh()->turn_state)->toBe(TurnState::Running);
});
