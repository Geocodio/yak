<?php

use App\Enums\RunnerState;
use App\Mcp\YakToolCatalog;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Thread;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use App\Services\Connections\ThreadConnections;
use App\Services\IncusSandboxManager;
use App\Services\Threads\AuthProxyPlaceholders;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\PublicRepos\PublicRepoToolRouter;
use App\Services\Threads\RunnerDelivery;
use App\Services\Threads\SandboxAddress;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadDriver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

function commandsThread(): Thread
{
    return Thread::factory()->create(['sandbox_container' => 'thread-1', 'sandbox_state' => 'running', 'model' => 'opus']);
}

it('lets steps go on without auto mode only for a model that has none', function (bool $supportsAutoMode) {
    $thread = commandsThread();
    app(SandboxManager::class)->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));
    $placeholders = Mockery::mock(AuthProxyPlaceholders::class);
    $placeholders->shouldReceive('issue')->andReturn('yakph-test');
    $models = Mockery::mock(ClaudeModelCatalog::class)->makePartial();
    $models->shouldReceive('supportsAutoMode')->with('opus')->andReturn($supportsAutoMode);

    (new ThreadCommands(app(BrokerStreams::class), app(SandboxManager::class), $placeholders, $models, app(RunnerDelivery::class)))
        ->startRunner($thread, ClaudeAccount::factory()->create(), 'session-1', 'Be brief.');

    expect(app(BrokerStreams::class)->commands('threads:' . $thread->id)[0]['start']['allowStepsWithoutAutoMode'])->toBe(! $supportsAutoMode);
})->with(['auto mode' => true, 'no auto mode' => false]);

it('sends start_runner with the placeholder and never a credential', function () {
    $thread = commandsThread();
    $thread->forceFill(['prompt_pushable_repositories' => ['acme/app'], 'settings_baseline_skills' => ['3f9c2ab']]);
    $account = ClaudeAccount::factory()->create(['secret' => 'sk-ant-oat01-supersecret']);
    app(SandboxManager::class)->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));

    $placeholders = Mockery::mock(AuthProxyPlaceholders::class);
    $placeholders->shouldReceive('issue')->once()->with(Mockery::on(fn ($subject) => $subject->is($thread)), Mockery::on(fn ($given) => $given->is($account)), '10.100.0.7')->andReturn('yakph-test');

    (new ThreadCommands(app(BrokerStreams::class), app(SandboxManager::class), $placeholders, app(ClaudeModelCatalog::class), app(RunnerDelivery::class)))
        ->startRunner($thread, $account, 'session-1', 'Be brief.');

    $command = app(BrokerStreams::class)->commands('threads:' . $thread->id)[0];

    expect($thread->fresh()->runner_pushable_repositories)->toBe(['acme/app'])
        ->and($thread->fresh()->runner_connections_fingerprint)->toBe(app(ThreadConnections::class)->fingerprint($thread))
        ->and($command['type'])->toBe('start_runner')
        ->and($command['container'])->toBe('thread-1')
        ->and($command['uid'])->toBe(1001)
        ->and($command['cwd'])->toBe('/workspace')
        ->and($command['start']['type'])->toBe('start_auto')
        ->and($command['start']['model'])->toBe('claude-opus-5-6')
        ->and($command['start']['appendSystemPrompt'])->toBe('Be brief.')
        ->and($command['start']['permissionMode'])->toBe('auto')
        ->and($command['start']['trustedSkills'])->toBe(['3f9c2ab'])
        ->and($command['start']['askUserQuestion'])->toBeTrue()
        ->and($command['start']['allowStepsWithoutAutoMode'])->toBeFalse()
        ->and($command['start']['resume'])->toBe('session-1')
        ->and($command['start']['partial'])->toBeTrue()
        ->and($command['start']['connections'])->toBe([])
        ->and($command['start']['settingSources'])->toBe(['user', 'project', 'local'])
        ->and($command['start']['outputStyle'])->toBeNull()
        ->and($command['start']['claudeConfigDir'])->toBe($thread->claude_config_dir)
        ->and($command['start']['placeholder'])->toBe('yakph-test')
        ->and($command['start']['anthropicBaseUrl'])->toBe(config('yak.threads.auth_proxy_url'))
        ->and($command['start']['disallowedTools'])->toBe(['ScheduleWakeup', 'CronCreate', 'CronDelete', 'CronList', 'TodoWrite', 'TaskCreate', 'TaskUpdate', 'TaskGet', 'TaskList', 'EnterPlanMode', 'ExitPlanMode'])
        ->and(collect($command['start']['yakTools'])->pluck('name')->all())->toContain('find_threads', 'propose_plan')->not->toContain('finish_run', 'request_details')
        ->and(array_keys($command['start']['yakTools'][0]))->toBe(['name', 'description', 'inputSchema', 'alwaysLoad'])
        ->and(json_encode($command))->not->toContain('supersecret');

    $thread->refresh();
    expect($thread->runner_state)->toBe(RunnerState::Starting)
        ->and($thread->runner_claude_account_id)->toBe($account->id)
        ->and($thread->getAttribute('runner_model'))->toBe('opus')
        ->and($thread->getAttribute('append_system_prompt'))->toBe('Be brief.');
});

it('holds start_runner back until the transaction that issued its placeholder commits', function () {
    $thread = commandsThread();
    app(SandboxManager::class)->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));
    $channel = 'threads:' . $thread->id;

    DB::transaction(function () use ($thread, $channel): void {
        app(ThreadCommands::class)->startRunner($thread, ClaudeAccount::factory()->create(), null, 'Be brief.');
        app(ThreadCommands::class)->turn($thread, 'uuid-1', 'Continue.');

        expect(app(BrokerStreams::class)->commands($channel))->toBe([]);
    });

    expect(array_column(app(BrokerStreams::class)->commands($channel), 'type'))->toBe(['start_runner', 'turn']);
});

/** Placeholders during whose issue the replaced runner's exit reaches the thread driver. */
function placeholdersIssuedWhileTheOldRunnerExits(Thread $thread): AuthProxyPlaceholders
{
    return new class($thread) extends AuthProxyPlaceholders
    {
        public string $issued = '';

        public function __construct(private readonly Thread $thread) {}

        public function issue(Thread|string $subject, ClaudeAccount $account, string $containerIp, ?string $containerName = null): string
        {
            $this->issued = parent::issue($subject, $account, $containerIp, $containerName);
            app(ThreadDriver::class)->handle(app(BrokerStreams::class)->pushOut('threads:' . $this->thread->id, 1, 1, ['type' => 'broker', 'event' => 'runner_exited', 'generation' => 1, 'exit_code' => 0], fromBroker: true));

            return $this->issued;
        }
    };
}

it('keeps the placeholder of the new runner when the exit of the one it replaces arrives late', function () {
    $thread = commandsThread();
    $thread->forceFill(['runner_state' => RunnerState::Idle, 'runner_generation' => 1])->save();
    app(SandboxManager::class)->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));
    $account = ClaudeAccount::factory()->create();
    $placeholders = placeholdersIssuedWhileTheOldRunnerExits($thread);
    app()->instance(AuthProxyPlaceholders::class, $placeholders);

    app(ThreadCommands::class)->startRunner($thread, $account, null, 'Be brief.');

    expect($placeholders->resolve($placeholders->issued, '10.100.0.7')?->is($account))->toBeTrue()
        ->and($thread->refresh()->runner_state)->toBe(RunnerState::Starting);
});

it('leaves the thread without a runner when the start fails half way', function () {
    $thread = commandsThread();
    $thread->forceFill(['runner_state' => RunnerState::Idle, 'runner_generation' => 1])->save();
    $placeholder = app(AuthProxyPlaceholders::class)->issue($thread, ClaudeAccount::factory()->create(), '10.100.0.7');
    app(SandboxManager::class)->queueExecResult(Process::result('no address'));

    expect(fn () => app(ThreadCommands::class)->startRunner($thread, ClaudeAccount::factory()->create(), null, 'Be brief.'))->toThrow(RuntimeException::class)
        ->and($thread->refresh()->runner_state)->toBe(RunnerState::None)
        ->and(app(AuthProxyPlaceholders::class)->resolve($placeholder, '10.100.0.7'))->toBeNull();
});

it('sends the Yak tools of this kind of thread and leaves out the ones that refuse every call', function (Closure $makeThread, array $hidden) {
    $thread = $makeThread();
    app(SandboxManager::class)->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));
    app(ThreadCommands::class)->startRunner($thread, ClaudeAccount::factory()->create(), null, 'Be brief.');

    $names = collect(app(BrokerStreams::class)->commands('threads:' . $thread->id)[0]['start']['yakTools'])->pluck('name')->all();

    expect(array_intersect($names, $hidden))->toBe([])
        ->and($names)->toBe(collect(app(YakToolCatalog::class)->forThread($thread))->pluck('name')->all());
})->with([
    'main thread' => [fn () => commandsThread(), ['finish_run', 'request_details']],
    'automation run' => [function () {
        $thread = commandsThread();
        $thread->forceFill(['automation_run_id' => AutomationRun::factory()->create()->id])->save();

        return $thread;
    }, ['request_details']],
    'sub-thread' => [function () {
        $thread = commandsThread();
        $parent = Thread::factory()->create();
        $thread->forceFill(['parent_thread_id' => $parent->id, 'root_thread_id' => $parent->id])->save();

        return $thread;
    }, ['spawn_thread', 'propose_plan', 'set_checklist', 'set_remaining_work', 'report_joint_test', 'finish_run', 'request_details']],
    'limited thread' => [function () {
        $thread = commandsThread();
        Thread::query()->whereKey($thread->id)->update(['has_public_repo_limits' => true]);

        return $thread->refresh();
    }, ['finish_run', ...PublicRepoToolRouter::HIDDEN_TOOLS]],
]);

it('starts the runner without partial messages when streaming is switched off', function () {
    config(['yak.threads.stream_replies' => false]);
    $thread = commandsThread();
    $account = ClaudeAccount::factory()->create();
    app(SandboxManager::class)->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));

    (new ThreadCommands(app(BrokerStreams::class), app(SandboxManager::class), app(AuthProxyPlaceholders::class), app(ClaudeModelCatalog::class), app(RunnerDelivery::class)))
        ->startRunner($thread, $account, 'session-1', 'Be brief.');

    expect(app(BrokerStreams::class)->commands('threads:' . $thread->id)[0]['start']['partial'])->toBeFalse();
});

it('points the runner at the pushed MCP config only when the host has one', function () {
    $thread = commandsThread();
    $placeholders = Mockery::mock(AuthProxyPlaceholders::class);
    $placeholders->shouldReceive('issue')->andReturn('yakph');
    $commands = new ThreadCommands(app(BrokerStreams::class), app(SandboxManager::class), $placeholders, app(ClaudeModelCatalog::class), app(RunnerDelivery::class));
    app(SandboxManager::class)->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));
    app(SandboxManager::class)->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));
    $account = ClaudeAccount::factory()->create();

    config(['yak.mcp_config_path' => null]);
    $commands->startRunner($thread, $account, null, 'x');

    $file = tempnam(sys_get_temp_dir(), 'mcp');
    config(['yak.mcp_config_path' => $file]);
    $commands->startRunner($thread, $account, null, 'x');
    unlink($file);

    $sent = app(BrokerStreams::class)->commands('threads:' . $thread->id);
    expect($sent[0]['start']['mcpConfigPath'])->toBeNull()
        ->and($sent[1]['start']['mcpConfigPath'])->toBe('/home/yak/mcp-config.json');
});

it('sends each command type', function (Closure $send, array $expected) {
    $thread = commandsThread();
    $commands = new ThreadCommands(app(BrokerStreams::class), app(SandboxManager::class), Mockery::mock(AuthProxyPlaceholders::class), app(ClaudeModelCatalog::class), app(RunnerDelivery::class));

    $send($commands, $thread);

    expect(app(BrokerStreams::class)->commands('threads:' . $thread->id))->toBe([$expected])
        ->and(app(BrokerStreams::class)->channels('threads:'))->toBe(['threads:' . $thread->id]);
})->with([
    'turn' => [fn ($commands, $thread) => $commands->turn($thread, 'u1', 'hello'), ['type' => 'turn', 'uuid' => 'u1', 'text' => 'hello']],
    'turn with priority' => [fn ($commands, $thread) => $commands->turn($thread, 'u1', 'hello', 'now'), ['type' => 'turn', 'uuid' => 'u1', 'text' => 'hello', 'priority' => 'now']],
    'steer' => [fn ($commands, $thread) => $commands->steer($thread, 'u2', 'psst', 'next'), ['type' => 'steer', 'uuid' => 'u2', 'text' => 'psst', 'priority' => 'next']],
    'interrupt' => [fn ($commands, $thread) => $commands->interrupt($thread), ['type' => 'interrupt']],
    'set_model' => [fn ($commands, $thread) => $commands->setModel($thread, 'sonnet'), ['type' => 'set_model', 'model' => 'claude-sonnet-5-6']],
    'set_effort' => [fn ($commands, $thread) => $commands->setEffort($thread, 'high'), ['type' => 'set_effort', 'effort' => 'high']],
    'set_effort to the default' => [fn ($commands, $thread) => $commands->setEffort($thread, null), ['type' => 'set_effort', 'effort' => null]],
    'end' => [fn ($commands, $thread) => $commands->end($thread), ['type' => 'end']],
    'kill' => [fn ($commands, $thread) => $commands->kill($thread), ['type' => 'kill']],
    'tool_result' => [fn ($commands, $thread) => $commands->toolResult($thread, 'c1', true, 'nope'), ['type' => 'tool_result', 'call_id' => 'c1', 'is_error' => true, 'content' => 'nope']],
]);

it('puts the thread effort in the start payload and tracks it on the runner', function () {
    $thread = commandsThread();
    $thread->forceFill(['effort' => 'xhigh'])->save();
    $placeholders = Mockery::mock(AuthProxyPlaceholders::class);
    $placeholders->shouldReceive('issue')->andReturn('yakph');
    app(SandboxManager::class)->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));
    $commands = new ThreadCommands(app(BrokerStreams::class), app(SandboxManager::class), $placeholders, app(ClaudeModelCatalog::class), app(RunnerDelivery::class));

    $commands->startRunner($thread, ClaudeAccount::factory()->create(), null, 'Be brief.');
    $commands->setEffort($thread, 'low');

    expect(app(BrokerStreams::class)->commands('threads:' . $thread->id)[0]['start']['effort'])->toBe('xhigh')
        ->and($thread->fresh()->runner_effort)->toBe('low');
});

it('tracks the runner state for model, end and the channel name', function () {
    $thread = commandsThread();
    $commands = new ThreadCommands(app(BrokerStreams::class), app(SandboxManager::class), Mockery::mock(AuthProxyPlaceholders::class), app(ClaudeModelCatalog::class), app(RunnerDelivery::class));

    $commands->setModel($thread, 'sonnet');
    $commands->end($thread);

    expect($commands->channel($thread))->toBe('threads:' . $thread->id)
        ->and($thread->fresh()->runner_state)->toBe(RunnerState::Stopping)
        ->and(Thread::query()->whereKey($thread->id)->value('runner_model'))->toBe('sonnet');
});

it('sends the hidden tool names as well, for a runner that kept its older list', function () {
    $thread = commandsThread();
    app(SandboxManager::class)->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));
    app(ThreadCommands::class)->startRunner($thread, ClaudeAccount::factory()->create(), null, 'Be brief.');

    $start = app(BrokerStreams::class)->commands('threads:' . $thread->id)[0]['start'];

    expect($start['hiddenYakTools'])->toContain('finish_run', 'request_details')->not->toContain('find_threads')
        ->and(array_values(array_intersect($start['hiddenYakTools'], array_column($start['yakTools'], 'name'))))->toBe([]);
});

it('sends the settings baseline Yak knows from outside the sandbox, and reads no settings file in it', function () {
    $thread = commandsThread();
    $thread->forceFill(['settings_baseline' => ['project' => str_repeat('a', 64)]])->save();
    $sandbox = app(SandboxManager::class);
    $sandbox->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));

    app(ThreadCommands::class)->startRunner($thread, ClaudeAccount::factory()->create(), null, 'Be brief.');

    $command = app(BrokerStreams::class)->commands('threads:' . $thread->id)[0];
    $execs = collect($sandbox->calls)->where('operation', 'exec')->pluck('arguments.command');

    expect((array) $command['start']['settingsBaseline'])->toBe([
        "{$thread->claude_config_dir}/settings.json" => 'absent',
        '/workspace/.claude/settings.json' => str_repeat('a', 64),
        '/workspace/.claude/settings.local.json' => 'absent',
        '/etc/claude-code/managed-settings.json' => 'absent',
        '/etc/claude-code/managed-settings.d' => 'absent',
    ])
        ->and($command['start']['settingsChanged'])->toBeFalse()
        ->and($execs->all())->toBe([SandboxAddress::COMMAND]);
});

it('compares a resumed session with the change a person accepted, and a fresh one with the default branch again', function () {
    $thread = commandsThread();
    $thread->forceFill(['settings_baseline' => ['project' => str_repeat('a', 64)], 'settings_accepted' => ['project' => str_repeat('b', 64), 'content' => '{}']])->save();
    $sandbox = app(SandboxManager::class);
    $sandbox->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));
    $sandbox->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));

    app(ThreadCommands::class)->startRunner($thread, ClaudeAccount::factory()->create(), 'session-1', 'Be brief.');
    $thread->forceFill(['fresh_session_pending' => true])->save();
    app(ThreadCommands::class)->startRunner($thread->fresh(), ClaudeAccount::factory()->create(), null, 'Be brief.');

    $starts = collect(app(BrokerStreams::class)->commands('threads:' . $thread->id))->pluck('start.settingsBaseline')->map(fn ($baseline) => ((array) $baseline)['/workspace/.claude/settings.json'])->all();

    expect($starts)->toBe([str_repeat('b', 64), str_repeat('a', 64)])
        ->and($thread->fresh()->settings_accepted)->toBeNull();
});

it('starts the first session against a change a person accepted before any session ran', function () {
    $thread = commandsThread();
    $thread->forceFill(['settings_baseline' => ['project' => str_repeat('a', 64)], 'settings_accepted' => ['project' => str_repeat('b', 64), 'content' => '{}']])->save();
    app(SandboxManager::class)->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));

    app(ThreadCommands::class)->startRunner($thread, ClaudeAccount::factory()->create(), null, 'Be brief.');

    expect(((array) app(BrokerStreams::class)->commands('threads:' . $thread->id)[0]['start']['settingsBaseline'])['/workspace/.claude/settings.json'])->toBe(str_repeat('b', 64))
        ->and($thread->fresh()->settings_accepted)->not->toBeNull();
});

it('sends no baseline while the thread has none, so the runner does not start the session', function () {
    $thread = commandsThread();
    $thread->forceFill(['settings_baseline' => null, 'settings_baseline_commit' => null])->save();
    app(SandboxManager::class)->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));

    app(ThreadCommands::class)->startRunner($thread, ClaudeAccount::factory()->create(), null, 'Be brief.');

    expect(app(BrokerStreams::class)->commands('threads:' . $thread->id)[0]['start']['settingsBaseline'])->toBeNull();
});

it('tells the runner that the settings changed once, so a restored file does not start the session', function () {
    $thread = commandsThread();
    $thread->forceFill(['settings_changed_at' => now()])->save();
    app(SandboxManager::class)->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));

    app(ThreadCommands::class)->startRunner($thread, ClaudeAccount::factory()->create(), 'session-1', 'Be brief.');

    expect(app(BrokerStreams::class)->commands('threads:' . $thread->id)[0]['start']['settingsChanged'])->toBeTrue();
});

it('starts the runner of a thread on a runner server with the joined name for the sandbox and the plain name for the broker', function () {
    $thread = Thread::factory()->create(['sandbox_host' => 'runner-1', 'sandbox_container' => 'yak-thread-5', 'sandbox_state' => 'running']);
    reachableServer('runner-1');
    app(SandboxManager::class)->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));
    $delivery = Mockery::mock(RunnerDelivery::class);
    $delivery->shouldReceive('ensure')->once()->with('runner-1:yak-thread-5')->andReturnTrue();
    $incus = Mockery::mock(IncusSandboxManager::class);
    $incus->shouldReceive('pushPlugins')->once()->with('runner-1:yak-thread-5')->andReturnFalse();
    app()->instance(IncusSandboxManager::class, $incus);
    $placeholders = Mockery::mock(AuthProxyPlaceholders::class);
    $placeholders->shouldReceive('issue')->andReturn('yakph-test');

    (new ThreadCommands(app(BrokerStreams::class), app(SandboxManager::class), $placeholders, app(ClaudeModelCatalog::class), $delivery))
        ->startRunner($thread, ClaudeAccount::factory()->create(), null, 'Be brief.');

    $command = app(BrokerStreams::class)->commands("threads:{$thread->id}@runner-1")[0];

    expect($command['type'])->toBe('start_runner')
        ->and($command['container'])->toBe('yak-thread-5')
        ->and(app(BrokerStreams::class)->commands("threads:{$thread->id}"))->toBe([]);
});

it('leaves the thread without a runner and sends nothing when its server does not answer', function () {
    Process::fake();
    $thread = Thread::factory()->create(['sandbox_container' => 'yak-thread-1', 'sandbox_host' => 'runner-1', 'sandbox_state' => 'running']);

    app(ThreadCommands::class)->startRunner($thread, ClaudeAccount::factory()->create(), null, 'Be brief.');

    Process::assertNothingRan();
    expect(app(BrokerStreams::class)->commands('threads:' . $thread->id . '@runner-1'))->toBe([])
        ->and($thread->fresh()->runner_state)->toBe(RunnerState::None)
        ->and($thread->fresh()->runner_restart_at)->not->toBeNull();
});
