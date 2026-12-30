<?php

use App\Enums\RunnerState;
use App\Enums\ThreadAgentStatus;
use App\Enums\TurnState;
use App\Events\TurnFailed;
use App\Exceptions\ThreadActionRefused;
use App\Models\ClaudeAccount;
use App\Models\TaskRun;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadAgent;
use App\Models\ThreadEvent;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use App\Services\Stacks\StopStack;
use App\Services\Tasks\TaskActions;
use App\Services\Teleport\TeleportDownPreparer;
use App\Services\Threads\AuthProxyPlaceholders;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\RunnerDelivery;
use App\Services\Threads\RunnerRecovery;
use App\Services\Threads\ThreadAgents;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;

require_once __DIR__ . '/../../../Support/ThreadTurnHelpers.php';

/** A runner that takes every command: recovery restarts it without a sandbox to exec in. */
function ignoreRunnerCommands(): void
{
    app()->instance(ThreadCommands::class, Mockery::mock(ThreadCommands::class)->shouldIgnoreMissing());
}

/** @param  array<string, mixed>  $line */
function brokerAgentLine(Thread $thread, array $line, int $generation = 1): void
{
    app(ThreadDriver::class)->handle(app(BrokerStreams::class)->pushOut('threads:' . $thread->id, $generation, 1, ['type' => 'broker', ...$line], fromBroker: true));
}

/** @return list<string> */
function runnerCommandTypes(Thread $thread): array
{
    return array_column(app(BrokerStreams::class)->commands('threads:' . $thread->id), 'type');
}

it('fails the running agents when their runner exits', function () {
    ignoreRunnerCommands();
    [$thread] = runningTurnFor();
    $running = ThreadAgent::factory()->count(2)->create(['thread_id' => $thread->id]);
    $done = ThreadAgent::factory()->finished()->create(['thread_id' => $thread->id]);

    brokerAgentLine($thread, ['event' => 'runner_exited', 'generation' => 1, 'exit_code' => 137]);

    expect($running->map->refresh()->pluck('status')->unique()->all())->toBe([ThreadAgentStatus::Failed])
        ->and($running[0]->summary)->toBe(ThreadAgents::RUNNER_LOST)
        ->and($running[0]->finished_at)->not->toBeNull()
        ->and($done->refresh()->status)->toBe(ThreadAgentStatus::Completed)
        ->and(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'agent.finished')->count())->toBe(2)
        ->and(ThreadAgent::hasRunning($thread->id))->toBeFalse();
});

it('fails the running agents when the broker restarts or the runner is not there', function (string $event) {
    ignoreRunnerCommands();
    [$thread] = runningTurnFor();
    $agent = ThreadAgent::factory()->create(['thread_id' => $thread->id]);

    brokerAgentLine($thread, ['event' => $event, 'uuid' => 'whatever']);

    expect($agent->refresh()->status)->toBe(ThreadAgentStatus::Failed);
})->with(['restarted', 'broker_started', 'no_runner']);

it('leaves the agents of a newer runner alone when an old one reports its end', function (string $event) {
    [$thread] = runningTurnFor();
    $thread->forceFill(['runner_generation' => 3])->save();
    $agent = ThreadAgent::factory()->create(['thread_id' => $thread->id]);

    brokerAgentLine($thread, ['event' => $event, 'generation' => 2, 'uuid' => 'x'], generation: 2);

    expect($agent->refresh()->status)->toBe(ThreadAgentStatus::Running);
})->with(['runner_exited', 'no_runner']);

it('fails the agents of a thread whose runner is gone on the next tick and keeps the others', function () {
    [$gone] = runningTurnFor();
    $gone->forceFill(['runner_state' => RunnerState::None])->save();
    [$alive] = runningTurnFor();
    $orphan = ThreadAgent::factory()->create(['thread_id' => $gone->id]);
    $healthy = ThreadAgent::factory()->create(['thread_id' => $alive->id]);

    app(ThreadDriver::class)->tick();

    expect($orphan->refresh()->status)->toBe(ThreadAgentStatus::Failed)
        ->and($healthy->refresh()->status)->toBe(ThreadAgentStatus::Running);
});

it('fails the agents when the runner of a running turn is restarted', function () {
    ignoreRunnerCommands();
    [$thread] = runningTurnFor(['prompt_uuid' => '00000000-0000-4000-8000-000000000002', 'prompt' => 'Do it']);
    $thread->forceFill(['runner_state' => RunnerState::None])->save();
    $agent = ThreadAgent::factory()->create(['thread_id' => $thread->id]);

    app(RunnerRecovery::class)->recover($thread);

    expect($agent->refresh()->status)->toBe(ThreadAgentStatus::Failed);
});

it('sends the stop command of one agent to the runner', function () {
    $thread = Thread::factory()->create();

    app(ThreadCommands::class)->stopAgent($thread, 'a123');

    expect(app(BrokerStreams::class)->commands('threads:' . $thread->id))->toBe([['type' => 'stop_agent', 'taskId' => 'a123']]);
});

it('tells the runner whether subagents are on and which nested option to use', function (bool $subagents, bool $nested) {
    config(['yak.threads.subagents' => $subagents, 'yak.threads.subagents_forward_nested' => $nested]);
    $thread = Thread::factory()->create(['sandbox_container' => 'thread-1', 'sandbox_state' => 'running', 'model' => 'opus']);
    $placeholders = Mockery::mock(AuthProxyPlaceholders::class);
    $placeholders->shouldReceive('issue')->andReturn('yakph-test');
    app(SandboxManager::class)->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));

    (new ThreadCommands(app(BrokerStreams::class), app(SandboxManager::class), $placeholders, app(ClaudeModelCatalog::class), app(RunnerDelivery::class)))
        ->startRunner($thread, ClaudeAccount::factory()->create(), null, 'x');

    $start = app(BrokerStreams::class)->commands('threads:' . $thread->id)[0]['start'];

    expect($start['subagents'])->toBe($subagents)->and($start['forwardNestedSubagentToolCalls'])->toBe($nested);
})->with([[true, true], [true, false], [false, false]]);

it('stops the agents of a stopped stack, as the composer Stop does not', function () {
    [$thread] = runningTurnFor();
    ThreadAgent::factory()->count(2)->create(['thread_id' => $thread->id]);
    $commands = Mockery::mock(ThreadCommands::class)->shouldIgnoreMissing();
    app()->instance(ThreadCommands::class, $commands);

    app(ThreadTurns::class)->stop($thread);
    expect(ThreadAgent::query()->whereNotNull('stop_requested_at')->count())->toBe(0);

    $commands->shouldReceive('stopAgent')->twice();
    app(StopStack::class)->stop($thread);

    expect(ThreadAgent::query()->whereNotNull('stop_requested_at')->count())->toBe(2);
});

it('stops the agents before a task moves and before a thread moves to a computer', function () {
    [$thread, $run] = runningTurnFor();
    $thread->forceFill(['runner_state' => RunnerState::Idle])->save();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $run->update(['turn_state' => TurnState::Completed]);
    ThreadAgent::factory()->create(['thread_id' => $thread->id]);

    $move = new ReflectionMethod(TaskActions::class, 'stopTurnBeforeMove');
    expect(fn () => $move->invoke(app(TaskActions::class), $task->refresh(), 'acme/other'))->toThrow(ThreadActionRefused::class);
    expect(runnerCommandTypes($thread))->toBe(['stop_agent']);

    ThreadAgent::query()->update(['stop_requested_at' => null]);
    $teleport = Teleport::factory()->down()->create(['thread_id' => $thread->id]);
    $settle = new ReflectionMethod(TeleportDownPreparer::class, 'settleTurn');
    expect($settle->invoke(app(TeleportDownPreparer::class), $teleport, $thread))->toBeFalse();
    expect(runnerCommandTypes($thread))->toBe(['stop_agent', 'stop_agent']);
});

it('stops a runaway turn without stopping the agents or giving them a time limit', function () {
    Event::fake([TurnFailed::class]);
    [$thread, $run] = runningTurnFor();
    $agent = ThreadAgent::factory()->create(['thread_id' => $thread->id, 'started_at' => now()->subDays(2)]);

    $this->travel(241)->minutes();
    app(ThreadDriver::class)->tick();

    expect(TaskRun::query()->findOrFail($run->id)->turn_state)->toBe(TurnState::StoppedByGuard)
        ->and(runnerCommandTypes($thread))->toContain('interrupt')->not->toContain('stop_agent')
        ->and($agent->refresh()->status)->toBe(ThreadAgentStatus::Running);
});

it('indexes the agents by status and thread for the orphan sweep', function () {
    expect(Schema::hasIndex('thread_agents', ['status', 'thread_id']))->toBeTrue();
});
