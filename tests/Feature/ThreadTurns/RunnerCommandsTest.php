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

/** A thread whose sandbox tells its address for this many runner starts. */
function threadTurnsCommandThread(int $starts = 1): Thread
{
    for ($start = 0; $start < $starts; $start++) {
        app(SandboxManager::class)->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));
    }

    return Thread::factory()->create(['sandbox_container' => 'thread-1', 'sandbox_state' => 'running', 'model' => 'opus']);
}

/** @return list<array<string, mixed>> */
function threadTurnsSent(Thread $thread): array
{
    return app(BrokerStreams::class)->commands('threads:' . $thread->id);
}

/** @return array<string, mixed> the start line of a runner started now */
function threadTurnsStart(Thread $thread, ?string $session = null): array
{
    app(ThreadCommands::class)->startRunner($thread, ClaudeAccount::factory()->create(), $session, 'Be brief.');
    $sent = threadTurnsSent($thread);

    return $sent[array_key_last($sent)]['start'];
}

it('sends start_runner with the placeholder of the sandbox address and never a credential', function (): void {
    $thread = threadTurnsCommandThread();
    $thread->forceFill(['prompt_pushable_repositories' => ['acme/app'], 'settings_baseline_skills' => ['3f9c2ab'], 'effort' => 'xhigh']);
    $account = ClaudeAccount::factory()->create(['secret' => 'sk-ant-oat01-supersecret']);
    $placeholders = Mockery::mock(AuthProxyPlaceholders::class);
    $placeholders->shouldReceive('issue')->once()->with(Mockery::on(fn ($subject) => $subject->is($thread)), Mockery::on(fn ($given) => $given->is($account)), '10.100.0.7')->andReturn('yakph-test');
    app()->instance(AuthProxyPlaceholders::class, $placeholders);

    app(ThreadCommands::class)->startRunner($thread, $account, 'session-1', 'Be brief.');

    $command = threadTurnsSent($thread)[0];
    $start = $command['start'];

    foreach ([
        'type' => 'start_auto',
        'model' => 'claude-opus-5-6',
        'effort' => 'xhigh',
        'appendSystemPrompt' => 'Be brief.',
        'permissionMode' => 'auto',
        'trustedSkills' => ['3f9c2ab'],
        'askUserQuestion' => true,
        'allowStepsWithoutAutoMode' => false,
        'resume' => 'session-1',
        'partial' => true,
        'connections' => [],
        'settingSources' => ['user', 'project', 'local'],
        'outputStyle' => null,
        'claudeConfigDir' => $thread->claude_config_dir,
        'placeholder' => 'yakph-test',
        'anthropicBaseUrl' => config('yak.threads.auth_proxy_url'),
        'disallowedTools' => ['ScheduleWakeup', 'CronCreate', 'CronDelete', 'CronList', 'TodoWrite', 'TaskCreate', 'TaskUpdate', 'TaskGet', 'TaskList', 'EnterPlanMode', 'ExitPlanMode'],
    ] as $key => $value) {
        expect($start)->toHaveKey($key)
            ->and($start[$key])->toBe($value, $key);
    }

    expect($command['type'])->toBe('start_runner')
        ->and($command['container'])->toBe('thread-1')
        ->and($command['uid'])->toBe(1001)
        ->and($command['cwd'])->toBe('/workspace')
        ->and(array_column($start['yakTools'], 'name'))->toContain('find_threads', 'propose_plan')->not->toContain('finish_run')->not->toContain('request_details')
        ->and(array_keys($start['yakTools'][0]))->toBe(['name', 'description', 'inputSchema', 'alwaysLoad'])
        // A runner that kept an older list reads the hidden names instead.
        ->and($start['hiddenYakTools'])->toContain('finish_run', 'request_details')->not->toContain('find_threads')
        ->and(array_values(array_intersect($start['hiddenYakTools'], array_column($start['yakTools'], 'name'))))->toBe([])
        ->and(json_encode($command))->not->toContain('supersecret');

    $thread->refresh();
    expect($thread->runner_state)->toBe(RunnerState::Starting)
        ->and($thread->runner_claude_account_id)->toBe($account->id)
        ->and($thread->runner_model)->toBe('opus')
        ->and($thread->append_system_prompt)->toBe('Be brief.')
        ->and($thread->runner_pushable_repositories)->toBe(['acme/app'])
        ->and($thread->runner_connections_fingerprint)->toBe(app(ThreadConnections::class)->fingerprint($thread));

    app(ThreadCommands::class)->setEffort($thread, 'low');

    expect($thread->fresh()->runner_effort)->toBe('low');
});

it('lets steps go on without auto mode only for a model that has none', function (bool $supportsAutoMode): void {
    $models = Mockery::mock(ClaudeModelCatalog::class)->makePartial();
    $models->shouldReceive('supportsAutoMode')->with('opus')->andReturn($supportsAutoMode);
    app()->instance(ClaudeModelCatalog::class, $models);

    expect(threadTurnsStart(threadTurnsCommandThread())['allowStepsWithoutAutoMode'])->toBe(! $supportsAutoMode);
})->with(['auto mode' => true, 'no auto mode' => false]);

it('holds start_runner back until the transaction that issued its placeholder commits', function (): void {
    $thread = threadTurnsCommandThread();

    DB::transaction(function () use ($thread): void {
        app(ThreadCommands::class)->startRunner($thread, ClaudeAccount::factory()->create(), null, 'Be brief.');
        app(ThreadCommands::class)->turn($thread, 'uuid-1', 'Continue.');

        expect(threadTurnsSent($thread))->toBe([]);
    });

    expect(array_column(threadTurnsSent($thread), 'type'))->toBe(['start_runner', 'turn']);
});

it('keeps the placeholder of the new runner when the exit of the one it replaces arrives late', function (): void {
    $thread = threadTurnsCommandThread();
    $thread->forceFill(['runner_state' => RunnerState::Idle, 'runner_generation' => 1])->save();
    $account = ClaudeAccount::factory()->create();
    // The replaced runner's exit reaches the thread driver while the new placeholder is issued.
    $placeholders = new class($thread) extends AuthProxyPlaceholders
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
    app()->instance(AuthProxyPlaceholders::class, $placeholders);

    app(ThreadCommands::class)->startRunner($thread, $account, null, 'Be brief.');

    expect($placeholders->resolve($placeholders->issued, '10.100.0.7')?->is($account))->toBeTrue()
        ->and($thread->refresh()->runner_state)->toBe(RunnerState::Starting);
});

it('leaves the thread without a runner when the start fails half way', function (): void {
    $thread = threadTurnsCommandThread(0);
    $thread->forceFill(['runner_state' => RunnerState::Idle, 'runner_generation' => 1])->save();
    $placeholder = app(AuthProxyPlaceholders::class)->issue($thread, ClaudeAccount::factory()->create(), '10.100.0.7');
    app(SandboxManager::class)->queueExecResult(Process::result('no address'));

    expect(fn () => app(ThreadCommands::class)->startRunner($thread, ClaudeAccount::factory()->create(), null, 'Be brief.'))->toThrow(RuntimeException::class)
        ->and($thread->refresh()->runner_state)->toBe(RunnerState::None)
        ->and(app(AuthProxyPlaceholders::class)->resolve($placeholder, '10.100.0.7'))->toBeNull();
});

it('sends the Yak tools of this kind of thread and leaves out the ones that refuse every call', function (Closure $shape, array $hidden): void {
    $thread = $shape(threadTurnsCommandThread());

    $names = array_column(threadTurnsStart($thread)['yakTools'], 'name');

    expect(array_intersect($names, $hidden))->toBe([])
        ->and($names)->toBe(collect(app(YakToolCatalog::class)->forThread($thread))->pluck('name')->all());
})->with([
    'main thread' => [fn (Thread $thread) => $thread, ['finish_run', 'request_details']],
    'automation run' => [function (Thread $thread) {
        $thread->forceFill(['automation_run_id' => AutomationRun::factory()->create()->id])->save();

        return $thread;
    }, ['request_details']],
    'sub-thread' => [function (Thread $thread) {
        $parent = Thread::factory()->create();
        $thread->forceFill(['parent_thread_id' => $parent->id, 'root_thread_id' => $parent->id])->save();

        return $thread;
    }, ['spawn_thread', 'propose_plan', 'set_checklist', 'set_remaining_work', 'report_joint_test', 'finish_run', 'request_details']],
    'limited thread' => [function (Thread $thread) {
        Thread::query()->whereKey($thread->id)->update(['has_public_repo_limits' => true]);

        return $thread->refresh();
    }, fn () => ['finish_run', ...PublicRepoToolRouter::HIDDEN_TOOLS]],
]);

it('turns partial messages off with streaming, and names the pushed MCP config only when the host has one', function (): void {
    $thread = threadTurnsCommandThread(2);

    config(['yak.threads.stream_replies' => false, 'yak.mcp_config_path' => null]);
    $without = threadTurnsStart($thread);

    config(['yak.mcp_config_path' => __FILE__]);
    $with = threadTurnsStart($thread);

    expect($without['partial'])->toBeFalse()
        ->and($without['mcpConfigPath'])->toBeNull()
        ->and($with['mcpConfigPath'])->toBe('/home/yak/mcp-config.json');
});

it('sends each command type and tracks the model and the stop on the thread', function (): void {
    $thread = threadTurnsCommandThread(0);
    $commands = app(ThreadCommands::class);

    $commands->turn($thread, 'u1', 'hello');
    $commands->turn($thread, 'u1', 'hello', 'now');
    $commands->steer($thread, 'u2', 'psst', 'next');
    $commands->interrupt($thread);
    $commands->setModel($thread, 'sonnet');
    $commands->setEffort($thread, 'high');
    $commands->setEffort($thread, null);
    $commands->kill($thread);
    $commands->toolResult($thread, 'c1', true, 'nope');
    $commands->end($thread);

    expect(threadTurnsSent($thread))->toBe([
        ['type' => 'turn', 'uuid' => 'u1', 'text' => 'hello'],
        ['type' => 'turn', 'uuid' => 'u1', 'text' => 'hello', 'priority' => 'now'],
        ['type' => 'steer', 'uuid' => 'u2', 'text' => 'psst', 'priority' => 'next'],
        ['type' => 'interrupt'],
        ['type' => 'set_model', 'model' => 'claude-sonnet-5-6'],
        ['type' => 'set_effort', 'effort' => 'high'],
        ['type' => 'set_effort', 'effort' => null],
        ['type' => 'kill'],
        ['type' => 'tool_result', 'call_id' => 'c1', 'is_error' => true, 'content' => 'nope'],
        ['type' => 'end'],
    ])
        ->and(app(BrokerStreams::class)->channels('threads:'))->toBe(['threads:' . $thread->id])
        ->and($commands->channel($thread))->toBe('threads:' . $thread->id)
        ->and($thread->fresh()->runner_state)->toBe(RunnerState::Stopping)
        ->and($thread->fresh()->runner_model)->toBe('sonnet');
});

it('sends the settings baseline Yak knows from outside the sandbox, and reads no settings file in it', function (): void {
    $thread = threadTurnsCommandThread();
    $thread->forceFill(['settings_baseline' => ['project' => str_repeat('a', 64)], 'settings_changed_at' => null])->save();

    $start = threadTurnsStart($thread);

    expect((array) $start['settingsBaseline'])->toBe([
        "{$thread->claude_config_dir}/settings.json" => 'absent',
        '/workspace/.claude/settings.json' => str_repeat('a', 64),
        '/workspace/.claude/settings.local.json' => 'absent',
        '/etc/claude-code/managed-settings.json' => 'absent',
        '/etc/claude-code/managed-settings.d' => 'absent',
    ])
        ->and($start['settingsChanged'])->toBeFalse()
        ->and(collect(app(SandboxManager::class)->calls)->where('operation', 'exec')->pluck('arguments.command')->all())->toBe([SandboxAddress::COMMAND]);
});

it('compares a resumed session with the change a person accepted, and a fresh one with the default branch again', function (): void {
    $thread = threadTurnsCommandThread(2);
    $thread->forceFill(['settings_baseline' => ['project' => str_repeat('a', 64)], 'settings_accepted' => ['project' => str_repeat('b', 64), 'content' => '{}']])->save();

    $resumed = (array) threadTurnsStart($thread, 'session-1')['settingsBaseline'];
    $thread->forceFill(['fresh_session_pending' => true])->save();
    $fresh = (array) threadTurnsStart($thread->fresh())['settingsBaseline'];

    expect($resumed['/workspace/.claude/settings.json'])->toBe(str_repeat('b', 64))
        ->and($fresh['/workspace/.claude/settings.json'])->toBe(str_repeat('a', 64))
        ->and($thread->fresh()->settings_accepted)->toBeNull();
});

it('starts the first session against a change a person accepted before any session ran', function (): void {
    $thread = threadTurnsCommandThread();
    $thread->forceFill(['settings_baseline' => ['project' => str_repeat('a', 64)], 'settings_accepted' => ['project' => str_repeat('b', 64), 'content' => '{}']])->save();

    expect(((array) threadTurnsStart($thread)['settingsBaseline'])['/workspace/.claude/settings.json'])->toBe(str_repeat('b', 64))
        ->and($thread->fresh()->settings_accepted)->not->toBeNull();
});

it('sends no baseline while the thread has none, and says once that the settings changed', function (): void {
    $thread = threadTurnsCommandThread();
    $thread->forceFill(['settings_baseline' => null, 'settings_baseline_commit' => null, 'settings_changed_at' => now()])->save();

    $start = threadTurnsStart($thread, 'session-1');

    expect($start['settingsBaseline'])->toBeNull()
        ->and($start['settingsChanged'])->toBeTrue();
});

it('starts the runner of a thread on a runner server with the joined name for the sandbox and the plain name for the broker', function (): void {
    $thread = threadTurnsCommandThread();
    $thread->forceFill(['sandbox_host' => 'runner-1', 'sandbox_container' => 'yak-thread-5'])->save();
    reachableServer('runner-1');
    $delivery = Mockery::mock(RunnerDelivery::class);
    $delivery->shouldReceive('ensure')->once()->with('runner-1:yak-thread-5')->andReturnTrue();
    app()->instance(RunnerDelivery::class, $delivery);
    $incus = Mockery::mock(IncusSandboxManager::class);
    $incus->shouldReceive('pushPlugins')->once()->with('runner-1:yak-thread-5')->andReturnFalse();
    app()->instance(IncusSandboxManager::class, $incus);

    app(ThreadCommands::class)->startRunner($thread, ClaudeAccount::factory()->create(), null, 'Be brief.');

    $command = app(BrokerStreams::class)->commands("threads:{$thread->id}@runner-1")[0];

    expect($command['type'])->toBe('start_runner')
        ->and($command['container'])->toBe('yak-thread-5')
        ->and(threadTurnsSent($thread))->toBe([]);
});

it('leaves the thread without a runner and sends nothing when its server does not answer', function (): void {
    Process::fake();
    $thread = threadTurnsCommandThread(0);
    $thread->forceFill(['sandbox_host' => 'runner-1'])->save();

    app(ThreadCommands::class)->startRunner($thread, ClaudeAccount::factory()->create(), null, 'Be brief.');

    Process::assertNothingRan();
    expect(app(BrokerStreams::class)->commands('threads:' . $thread->id . '@runner-1'))->toBe([])
        ->and($thread->fresh()->runner_state)->toBe(RunnerState::None)
        ->and($thread->fresh()->runner_restart_at)->not->toBeNull();
});

it('gives the runner of a public repository thread no MCP config', function (bool $isLimited, ?string $path): void {
    config(['yak.mcp_config_path' => __FILE__]);
    $thread = threadTurnsCommandThread();
    $thread->forceFill(['has_public_repo_limits' => $isLimited])->saveQuietly();

    expect(threadTurnsStart($thread)['mcpConfigPath'])->toBe($path);
})->with([
    'private' => [false, '/home/yak/mcp-config.json'],
    'public' => [true, null],
]);
