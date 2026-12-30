<?php

use App\Agents\StreamEventHandler;
use App\DataTransferObjects\TaskStop;
use App\Enums\RunnerState;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Http\Resources\ThreadMessagesData;
use App\Jobs\PrepareShellUserJob;
use App\Jobs\RestartSandboxAfterOutOfMemoryJob;
use App\Models\TaskLog;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadSession;
use App\Models\ThreadTurnMessage;
use App\Models\YakTask;
use App\Services\Tasks\TaskStopSummary;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\RunnerRecovery;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\TurnResult;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Mockery\MockInterface;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';

const THREAD_DRIVER_OOM_UUID = '00000000-0000-4000-8000-000000000002';

const THREAD_DRIVER_NOTICE_UUID = '00000000-0000-4000-8000-000000000010';

/**
 * @return array{0: Thread, 1: TaskRun, 2: MockInterface}
 */
function threadDriverOomTurn(array $runAttributes = []): array
{
    // The after-turn shell preparation is not under test here and would run on the fake sandbox.
    if (! Queue::getFacadeRoot() instanceof QueueFake) {
        Queue::fake([PrepareShellUserJob::class]);
    }
    [$thread, $run] = runningTurnFor(['prompt_uuid' => THREAD_DRIVER_OOM_UUID, 'prompt' => 'Do the thing', ...$runAttributes]);
    $thread->forceFill(['runner_state' => RunnerState::None, 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-thread-oom'])->save();
    ThreadSession::factory()->create(['thread_id' => $thread->id, 'session_id' => 'session-1']);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'uuid' => $run->prompt_uuid, 'state' => TurnMessageState::Started]);

    $commands = Mockery::mock(ThreadCommands::class);
    $commands->shouldReceive('revokePlaceholder')->byDefault();
    $commands->shouldReceive('kill', 'startRunner')->byDefault();
    app()->instance(ThreadCommands::class, $commands);

    return [$thread, $run, $commands];
}

/** What the probe prints: memory.events, memory.max, memory.current, then ps. */
function threadDriverOomProbe(int $kills = 1): ProcessResult
{
    $ps = implode("\n", [...array_fill(0, 81, '  83886 node'), ...array_fill(0, 12, '  61440 php'), '   1024 bash']);

    return Process::result("low 0\nhigh 0\nmax 4\noom 2\noom_kill {$kills}\n---\n8589934592\n---\n8589000000\n---\n{$ps}\n");
}

function threadDriverOomCalls(string $operation): array
{
    return array_values(array_filter(app(SandboxManager::class)->calls, fn (array $call): bool => $call['operation'] === $operation));
}

it('restarts the sandbox and tells Claude exactly what happened on the first out-of-memory kill', function (): void {
    [$thread, $run, $commands] = threadDriverOomTurn();
    app(SandboxManager::class)->queueExecResult(threadDriverOomProbe());
    $commands->shouldReceive('turn')->once()->with(Mockery::any(), Mockery::type('string'), Mockery::on(fn (string $note): bool => str_contains($note, '8 GB limit')
        && str_contains($note, 'node ×81 6.5 GB')
        && str_contains($note, 'php ×12')
        && str_contains($note, 'restarted the sandbox')
        && str_contains($note, 'start again any services or containers')
        && str_contains($note, 'Stop the processes you start')));

    $events = [];
    app(RunnerRecovery::class)->recover($thread, $events);
    $thread->save();

    // The sandbox restarts outside the lock. A second tick that sees the marker does nothing.
    expect($events)->toHaveCount(1)
        ->and(threadDriverOomCalls('stop'))->toBe([])
        ->and($thread->refresh()->oom_restart['memory_limit'])->toBeNull()
        ->and(CarbonImmutable::parse($thread->runner_restart_at)->isFuture())->toBeTrue();

    app(RunnerRecovery::class)->recover($thread);
    app(RunnerRecovery::class)->finishOutOfMemoryRestart($thread->id);
    app(RunnerRecovery::class)->finishOutOfMemoryRestart($thread->id);

    expect(threadDriverOomCalls('stop'))->toHaveCount(1)
        ->and($thread->refresh()->oom_restart)->toBeNull()
        ->and(threadDriverOomCalls('setMemoryLimit')[0]['arguments']['limit'])->toBe('8GB')
        ->and(threadDriverOomCalls('start'))->toHaveCount(1)
        ->and($run->refresh()->restart_count)->toBe(0)
        ->and($run->oom_events)->toHaveCount(1)
        ->and($run->oom_events[0]['action'])->toBe('restarted')
        ->and($run->oom_events[0]['top'][0])->toBe(['command' => 'node', 'count' => 81, 'rssBytes' => 81 * 83886 * 1024])
        ->and($run->turn_state)->toBe(TurnState::Running)
        ->and(ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('intent', RunnerRecovery::INTENT)->count())->toBe(1);
});

it('gives the sandbox a bigger limit on the second out-of-memory kill', function (): void {
    [$thread, $run, $commands] = threadDriverOomTurn(['oom_events' => [['at' => now()->toDateTimeString(), 'limitBytes' => 8 * 1024 ** 3, 'usedBytes' => null, 'action' => 'restarted', 'raisedLimit' => null, 'top' => []]]]);
    app(SandboxManager::class)->queueExecResult(threadDriverOomProbe());
    $commands->shouldReceive('turn')->once()->with(Mockery::any(), Mockery::type('string'), Mockery::on(fn (string $note): bool => str_contains($note, 'larger limit of 12GB')));

    app(RunnerRecovery::class)->recover($thread);
    $thread->save();
    app(RunnerRecovery::class)->finishOutOfMemoryRestart($thread->id);

    expect(threadDriverOomCalls('setMemoryLimit')[0]['arguments']['limit'])->toBe('12GB')
        ->and($run->refresh()->oom_events[1]['action'])->toBe('raised')
        ->and($run->turn_state)->toBe(TurnState::Running);
});

it('stops the turn with a precise failure on the third out-of-memory kill', function (): void {
    $event = fn (string $action): array => ['at' => '2026-12-12 10:00:00', 'limitBytes' => 8 * 1024 ** 3, 'usedBytes' => null, 'action' => $action, 'raisedLimit' => null, 'top' => [['command' => 'node', 'count' => 81, 'rssBytes' => 6_600_000_000]]];
    [$thread, $run, $commands] = threadDriverOomTurn(['oom_events' => [$event('restarted'), $event('raised')]]);
    app(SandboxManager::class)->queueExecResult(threadDriverOomProbe());
    $commands->shouldNotReceive('turn');

    app(RunnerRecovery::class)->recover($thread);
    $thread->save();
    $run->refresh();

    expect($run->turn_state)->toBe(TurnState::Failed)
        ->and($run->runner_failure['category'])->toBe('sandbox_out_of_memory')
        ->and($run->runner_failure['summary'])->toStartWith('The sandbox ran out of memory again after a restart and a larger limit')
        ->and($run->runner_failure['detail'])->toStartWith('10:00 UTC, limit 8 GB: node ×81 6.1 GB')
        ->and($thread->refresh()->needs_sandbox_restart)->toBeTrue();

    $result = TurnResult::toAgentRunResult($run);

    expect($result->errorSubtype)->toBe('sandbox_out_of_memory')
        ->and($result->stop()->summary)->toBe($run->runner_failure['summary'])
        ->and(TaskStop::isSandboxOutOfMemoryStop($result->stop()->summary))->toBeTrue();
});

it('stops instead of raising the limit when the host has no room', function (): void {
    [$thread, $run, $commands] = threadDriverOomTurn(['oom_events' => [['at' => now()->toDateTimeString(), 'limitBytes' => 8 * 1024 ** 3, 'usedBytes' => null, 'action' => 'restarted', 'raisedLimit' => null, 'top' => []]]]);
    app(SandboxManager::class)->memoryBytes = 4 * 1024 ** 3;
    app(SandboxManager::class)->queueExecResult(threadDriverOomProbe());

    app(RunnerRecovery::class)->recover($thread);

    expect($run->refresh()->turn_state)->toBe(TurnState::Failed)
        ->and($run->runner_failure['summary'])->toContain('the host had no room')
        ->and(threadDriverOomCalls('setMemoryLimit'))->toBe([]);
});

it('restarts the runner as usual when the memory check times out or fails', function (): void {
    foreach (['The process exceeded the timeout.', 'sandbox gone'] as $case => $message) {
        [$thread, $run, $commands] = threadDriverOomTurn(['prompt_uuid' => (string) Str::uuid()]);
        app(SandboxManager::class)->calls = [];
        app(SandboxManager::class)->queueExecResult(new RuntimeException($message));
        $commands->shouldReceive('startRunner')->once();
        $commands->shouldReceive('turn')->once()->with(Mockery::any(), Mockery::type('string'), RunnerRecovery::CONTINUATION_TEXT);

        app(RunnerRecovery::class)->recover($thread);

        expect(threadDriverOomCalls('exec')[0]['arguments']['timeout'])->toBe(15, $message)
            ->and($run->refresh()->restart_count)->toBe(1, $message)
            ->and($run->oom_events)->toBeNull($message);
    }
});

it('names the signal and the count when the runner was killed without an out-of-memory kill', function (): void {
    config(['yak.threads.runner_restart_cap' => 3]);
    $start = CarbonImmutable::parse('2026-12-12 10:00:00');
    $errors = array_map(fn (int $second): array => ['at' => $start->addSeconds($second)->toIso8601String(), 'error' => 'Error: Claude Code process terminated by signal SIGKILL'], [0, 15, 30, 45]);
    [$thread, $run, $commands] = threadDriverOomTurn(['restart_count' => 3, 'runner_errors' => $errors]);
    app(SandboxManager::class)->queueExecResult(threadDriverOomProbe(kills: 0));
    $commands->shouldNotReceive('turn');
    $queued = ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'state' => TurnMessageState::Queued]);

    app(RunnerRecovery::class)->recover($thread);
    $run->refresh();

    expect($queued->refresh()->state)->toBe(TurnMessageState::Cancelled)
        ->and(ThreadTurnMessage::query()->where('task_run_id', $run->id)->whereIn('state', [TurnMessageState::Sent, TurnMessageState::Queued, TurnMessageState::Started])->count())->toBe(0)
        ->and($run->turn_state)->toBe(TurnState::Failed)
        ->and($run->runner_failure['summary'])->toBe('Claude Code was stopped by SIGKILL 4 times in 45 seconds; the sandbox did not run out of memory.')
        ->and(TurnResult::toAgentRunResult($run)->errorSubtype)->toBe('runner_sigkill');
});

it('restarts a paused sandbox instead of resuming it after an out-of-memory failure', function (): void {
    [$thread] = threadDriverOomTurn();
    $thread->forceFill(['sandbox_state' => ThreadSandboxState::Paused, 'needs_sandbox_restart' => true])->save();

    expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeTrue();

    $operations = array_column(app(SandboxManager::class)->calls, 'operation');

    expect($operations)->toContain('resume', 'stop', 'setMemoryLimit', 'start')
        ->and($thread->refresh()->needs_sandbox_restart)->toBeFalse()
        ->and($thread->sandbox_state)->toBe(ThreadSandboxState::Running);
});

it('logs the memory pressure report in plain words', function (): void {
    $task = YakTask::factory()->create();

    (new StreamEventHandler($task))->handle(['type' => 'runner', 'event' => 'memory_pressure', 'usedBytes' => 7 * 1024 ** 3, 'limitBytes' => 8 * 1024 ** 3, 'top' => [['command' => 'node', 'count' => 75, 'rssBytes' => 6_100_000_000], ['command' => 'php', 'count' => 12, 'rssBytes' => 700_000_000]]]);

    expect(TaskLog::query()->where('yak_task_id', $task->id)->latest('id')->value('message'))
        ->toBe('Sandbox memory at 7.0 of 8 GB; told Claude to free memory. Largest: node ×75 5.7 GB, php ×12 0.7 GB.');
});

it('shows memory notices in the conversation and hides recovery prompts', function (): void {
    [$thread, $run] = threadDriverOomTurn(['oom_events' => [
        ['at' => '2026-12-12 10:00:00', 'limitBytes' => 8 * 1024 ** 3, 'usedBytes' => 7 * 1024 ** 3, 'action' => 'warned', 'raisedLimit' => null, 'top' => [['command' => 'node', 'count' => 75, 'rssBytes' => 6_100_000_000]]],
        ['at' => '2026-12-12 10:05:00', 'limitBytes' => 8 * 1024 ** 3, 'usedBytes' => null, 'action' => 'restarted', 'raisedLimit' => null, 'top' => [['command' => 'node', 'count' => 81, 'rssBytes' => 7_000_000_000]]],
        ['at' => '2026-12-12 10:10:00', 'limitBytes' => 8 * 1024 ** 3, 'usedBytes' => null, 'action' => 'raised', 'raisedLimit' => '12GB', 'top' => []],
    ]]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'uuid' => THREAD_DRIVER_NOTICE_UUID, 'state' => TurnMessageState::Sent, 'intent' => RunnerRecovery::INTENT]);

    $rows = ThreadMessagesData::for($thread);
    $notices = array_values(array_filter($rows, fn (array $row): bool => isset($row['sandboxMemory'])));

    expect($notices)->toHaveCount(3)
        ->and($notices[0]['sandboxMemory']['title'])->toBe('The sandbox is close to its memory limit')
        ->and($notices[0]['sandboxMemory']['body'])->toBe('It is using 7.0 of 8 GB.')
        ->and($notices[0]['sandboxMemory']['footer'])->toBe('Yak was asked to stop processes it no longer needs.')
        ->and($notices[0]['sandboxMemory']['processes'])->toBe([['command' => 'node', 'count' => 75, 'memory' => '5.7 GB']])
        ->and($notices[1]['sandboxMemory']['title'])->toBe('The sandbox ran out of memory, so Yak restarted it')
        ->and($notices[1]['sandboxMemory']['footer'])->toBe('Yak picks up where it left off.')
        ->and($notices[2]['sandboxMemory']['title'])->toBe('The sandbox ran out of memory again, so Yak gave it 12 GB')
        ->and(array_column($rows, 'uuid'))->not->toContain(THREAD_DRIVER_NOTICE_UUID);
});

it('ends the turn with the out-of-memory stop when the sandbox cannot be restarted', function (): void {
    [$thread, $run, $commands] = threadDriverOomTurn();
    app(SandboxManager::class)->queueExecResult(threadDriverOomProbe());
    $commands->shouldNotReceive('turn');

    app(RunnerRecovery::class)->recover($thread);
    $thread->save();
    // The sandbox is gone, so the fake refuses to stop it.
    app(SandboxManager::class)->destroy($thread);
    app(RunnerRecovery::class)->finishOutOfMemoryRestart($thread->id);

    expect($run->refresh()->turn_state)->toBe(TurnState::Failed)
        ->and($run->runner_failure['summary'])->toStartWith('The sandbox ran out of memory')
        ->and($thread->refresh()->oom_restart)->toBeNull()
        ->and($thread->needs_sandbox_restart)->toBeTrue();
});

it('queues the restart job again when it never finished', function (): void {
    Queue::fake();
    [$thread] = threadDriverOomTurn();
    $thread->forceFill(['oom_restart' => ['memory_limit' => null, 'note' => 'x', 'occurrence' => 1], 'runner_restart_at' => now()->subSecond()])->save();

    app(RunnerRecovery::class)->recoverDue();

    Queue::assertPushed(RestartSandboxAfterOutOfMemoryJob::class, fn ($job) => $job->threadId === $thread->id);
});

it('tells the starter what to do next after a sandbox out-of-memory stop and after a Yak-side stop', function (): void {
    $outOfMemory = YakTask::factory()->failed()->create(['source' => 'manual']);
    $outOfMemory->recordStop(TaskStop::sandboxOutOfMemoryAgain([
        ['at' => '2026-12-12 10:00:00', 'limitBytes' => 8 * 1024 ** 3, 'top' => []],
    ], null, false));

    $yakSide = YakTask::factory()->failed()->create(['source' => 'manual']);
    $yakSide->recordStop(TaskStop::yakSideProblem('Process exited with code 1.'));

    expect(TaskStopSummary::for($outOfMemory->refresh()))
        ->toMatchArray([
            'nextStep' => 'Press Retry and Yak starts again in a fresh sandbox, or send a note, for example "run the browser test fewer times".',
            'isSandboxOutOfMemory' => true,
        ]);

    expect(TaskStopSummary::for($yakSide->refresh()))
        ->toMatchArray([
            'nextStep' => 'Press Retry and Yak will try again.',
            'isSandboxOutOfMemory' => false,
        ]);
});
