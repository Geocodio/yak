<?php

use App\DataTransferObjects\StreamEntry;
use App\Enums\RunnerState;
use App\Enums\TurnState;
use App\Events\RunnerExited;
use App\Models\TaskLog;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\YakTask;
use App\Services\Threads\AuthProxyPlaceholders;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadTurns;
use App\YakPromptBuilder;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';

const THREAD_DRIVER_GO_UUID = '00000000-0000-4000-8000-000000000002';

/**
 * @param  array<string, mixed>  $line
 */
function threadDriverBroker(Thread $thread, array $line, int $sequence = 1, bool $fromBroker = true): void
{
    app(ThreadDriver::class)->handle(app(BrokerStreams::class)->pushOut("threads:{$thread->id}", 1, $sequence, ['type' => 'broker', 'generation' => 1, ...$line], $fromBroker));
}

it('ends a runner once on its exit and ignores a stale or forged exit', function (): void {
    Event::fake([RunnerExited::class]);
    [$thread, $run] = runningTurnFor();
    $run->forceFill(['turn_state' => TurnState::Completed])->save();
    $thread->forceFill(['runner_generation' => 2])->save();
    $placeholders = Mockery::mock(AuthProxyPlaceholders::class);
    $placeholders->shouldReceive('revoke')->once();
    app()->instance(AuthProxyPlaceholders::class, $placeholders);
    $driver = app(ThreadDriver::class);
    $streams = app(BrokerStreams::class);
    $exit = fn (int $sequence, int $generation, bool $fromBroker): StreamEntry => $streams->pushOut("threads:{$thread->id}", 2, $sequence, ['type' => 'broker', 'event' => 'runner_exited', 'generation' => $generation, 'exit_code' => 3], $fromBroker);

    $driver->handle($exit(1, 2, fromBroker: false));
    $driver->handle($exit(2, 1, fromBroker: true));

    Event::assertNotDispatched(RunnerExited::class);
    expect($thread->refresh()->runner_state)->toBe(RunnerState::Busy);

    $current = $exit(3, 2, fromBroker: true);
    $driver->handle($current);
    $driver->handle($current);

    Event::assertDispatchedTimes(RunnerExited::class, 1);
    Event::assertDispatched(RunnerExited::class, fn (RunnerExited $event): bool => $event->thread->is($thread) && $event->generation === 2 && $event->exitCode === 3);
    expect($thread->refresh()->runner_state)->toBe(RunnerState::None);
});

it('starts no runner when an idle one exits or the broker restarts', function (): void {
    $commands = Mockery::mock(ThreadCommands::class);
    $commands->shouldReceive('revokePlaceholder')->twice();
    $commands->shouldNotReceive('startRunner');
    app()->instance(ThreadCommands::class, $commands);

    foreach (['runner_exited', 'restarted'] as $event) {
        [$thread, $run] = runningTurnFor();
        $run->forceFill(['turn_state' => TurnState::Completed])->save();
        $thread->forceFill(['runner_state' => RunnerState::Idle])->save();

        threadDriverBroker($thread, ['event' => $event, 'exit_code' => 0]);

        expect($thread->refresh()->runner_state)->toBe(RunnerState::None, $event);
    }
});

it('recovers a turn whose outstanding message found no runner, and only that', function (): void {
    [$thread, $run] = runningTurnFor(['prompt_uuid' => THREAD_DRIVER_GO_UUID, 'prompt' => 'Go']);
    $message = ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'uuid' => THREAD_DRIVER_GO_UUID, 'state' => 'started']);
    $commands = Mockery::mock(ThreadCommands::class);
    $commands->shouldReceive('revokePlaceholder', 'kill', 'startRunner')->once();
    $commands->shouldReceive('turn')->once()->with(Mockery::any(), THREAD_DRIVER_GO_UUID, 'Go');
    app()->instance(ThreadCommands::class, $commands);

    threadDriverBroker($thread, ['event' => 'no_runner', 'uuid' => THREAD_DRIVER_GO_UUID]);

    expect($run->refresh()->restart_count)->toBe(0);

    $message->forceFill(['state' => 'sent'])->save();
    threadDriverBroker($thread, ['event' => 'no_runner', 'uuid' => THREAD_DRIVER_GO_UUID], sequence: 2);

    expect($run->refresh()->restart_count)->toBe(1);
});

it('starts the runner again when the broker restarts while a recovery start is unconfirmed', function (): void {
    [$thread, $run] = runningTurnFor(['prompt_uuid' => THREAD_DRIVER_GO_UUID, 'prompt' => 'Go', 'restart_count' => 1]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'uuid' => THREAD_DRIVER_GO_UUID, 'state' => 'cancelled']);
    $thread->forceFill(['runner_state' => RunnerState::Starting])->save();
    $commands = Mockery::mock(ThreadCommands::class);
    $commands->shouldNotReceive('revokePlaceholder');
    $commands->shouldReceive('kill', 'startRunner', 'turn')->once();
    app()->instance(ThreadCommands::class, $commands);

    threadDriverBroker($thread, ['event' => 'restarted'], sequence: 2);

    expect($run->refresh()->restart_count)->toBe(2);
});

it('records the turn as running before the command reaches the broker', function (): void {
    [$thread, $run] = runningTurnFor(['prompt_uuid' => THREAD_DRIVER_GO_UUID, 'prompt' => 'Go']);
    $run->forceFill(['turn_state' => TurnState::Pending])->save();
    $thread->forceFill(['runner_state' => RunnerState::Idle])->save();
    $stateWhenSent = null;
    $commands = Mockery::mock(ThreadCommands::class);
    $commands->shouldReceive('setModel')->byDefault();
    $commands->shouldReceive('turn')->once()->andReturnUsing(function () use ($run, &$stateWhenSent): void {
        $stateWhenSent = $run->fresh()->getAttribute('turn_state');
    });
    app()->instance(ThreadCommands::class, $commands);

    app(ThreadTurns::class)->dispatchTurn($thread, $run);

    expect($stateWhenSent)->toBe(TurnState::Running);
});

it('starts a runner with the current standing instructions, and keeps those a sub-thread was given', function (): void {
    [$thread, $run] = runningTurnFor(['prompt_uuid' => THREAD_DRIVER_GO_UUID, 'prompt' => 'Go']);
    $run->forceFill(['turn_state' => TurnState::Pending])->save();
    $thread->forceFill(['runner_state' => RunnerState::None, 'append_system_prompt' => 'Old instructions.'])->save();
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo]);
    $commands = Mockery::mock(ThreadCommands::class);
    $commands->shouldReceive('startRunner')->once()->with(Mockery::any(), Mockery::any(), Mockery::any(), YakPromptBuilder::threadSystemPrompt($task, $thread), Mockery::any());
    $commands->shouldReceive('turn', 'setModel')->byDefault();
    app()->instance(ThreadCommands::class, $commands);

    app(ThreadTurns::class)->dispatchTurn($thread, $run);

    expect($thread->refresh()->append_system_prompt)->not->toBe('Old instructions.');

    $child = Thread::factory()->create(['parent_thread_id' => $thread->id, 'append_system_prompt' => 'Child rules.']);
    YakTask::factory()->create(['thread_id' => $child->id]);

    expect(YakPromptBuilder::refreshThreadSystemPrompt($child))->toBe('Child rules.');
});

it('deletes the streams when the runner ends for good and keeps them when it dies mid-turn', function (): void {
    [$ended] = runningTurnFor(['turn_state' => TurnState::Completed]);
    $ended->forceFill(['runner_state' => RunnerState::Stopping])->save();
    [$dying] = runningTurnFor(['prompt_uuid' => THREAD_DRIVER_GO_UUID, 'prompt' => 'Go']);
    $dying->forceFill(['sandbox_container' => 'thread-1', 'sandbox_state' => 'running'])->save();
    app(SandboxManager::class)->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));
    $streams = app(BrokerStreams::class);

    foreach ([[$ended, 0], [$dying, 137]] as [$thread, $exitCode]) {
        $streams->register("threads:{$thread->id}");
        threadDriverBroker($thread, ['event' => 'runner_exited', 'exit_code' => $exitCode]);
    }

    expect($streams->channels('threads:'))->toBe(["threads:{$dying->id}"])
        ->and($streams->outbound("threads:{$ended->id}"))->toBe([]);
});

it('logs a warning for a dropped oversized line and keeps the turn running', function (): void {
    [$thread, $run] = runningTurnFor();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $run->forceFill(['yak_task_id' => $task->id])->save();

    threadDriverBroker($thread, ['type' => 'broker.line_dropped', 'bytes' => 9000000]);

    expect(TaskLog::query()->where('level', 'warning')->where('message', 'runner_line_dropped')->sole()->metadata)->toMatchArray(['bytes' => 9000000])
        ->and((int) $thread->refresh()->getAttribute('applied_sequence'))->toBe(1)
        ->and($run->refresh()->turn_state)->toBe(TurnState::Running);
});

it('trims the stream to the catch-up window and never past the acknowledged entry', function (): void {
    $cutoff = now()->subMinutes((int) config('yak.threads.stream_catchup_minutes'))->getTimestampMs() . '-0';
    $streams = Mockery::mock(BrokerStreams::class);
    $streams->shouldReceive('trimBefore')->once()->with('threads:1', $cutoff);
    $streams->shouldReceive('trimBefore')->once()->with('threads:1', '5-0');
    app()->instance(BrokerStreams::class, $streams);

    app(ThreadDriver::class)->trimAfterAck(new StreamEntry('threads:1', now()->getTimestampMs() . '-0', 1, 1, []));
    app(ThreadDriver::class)->trimAfterAck(new StreamEntry('threads:1', '5-0', 1, 1, []));
});
