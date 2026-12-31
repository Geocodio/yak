<?php

use App\Agents\BrokerAgentRunner;
use App\DataTransferObjects\AgentRunRequest;
use App\DataTransferObjects\AgentRunResult;
use App\DataTransferObjects\HostReading;
use App\Enums\ClaudeAccountStatus;
use App\Enums\TaskMode;
use App\Exceptions\AccountSlotUnavailable;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\SandboxServerUnreachable;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountRoute;
use App\Models\ClaudeAccountUsageSample;
use App\Models\TaskLog;
use App\Models\TaskRun;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use App\Services\ClaudeAccounts\StoppedReviews;
use App\Services\ClaudeAccounts\UsageLimitNotice;
use App\Services\IncusSandboxManager;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Telemetry\RunContext;
use App\Services\Threads\AuthProxyPlaceholders;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\FakeBrokerStreams;
use Carbon\CarbonImmutable;
use Illuminate\Support\Sleep;
use Tests\Support\FakeSandboxManager;

/**
 * Keeps every command it was sent, since a finished run deletes its channel.
 */
class RecordingBrokerStreams extends FakeBrokerStreams
{
    /** @var list<array{channel: string, command: array<string, mixed>}> */
    public array $sent = [];

    public bool $failReads = false;

    public function command(string $channel, array $command): string
    {
        $this->sent[] = ['channel' => $channel, 'command' => $command];

        return parent::command($channel, $command);
    }

    public function read(array $channels, string $consumer, int $blockMilliseconds, int $count): array
    {
        return $this->failReads ? throw new RuntimeException('Redis went away') : parent::read($channels, $consumer, $blockMilliseconds, $count);
    }
}

beforeEach(function () {
    app()->singleton(BrokerStreams::class, RecordingBrokerStreams::class);
    Sleep::fake();
    Sleep::syncWithCarbon();

    config(['yak.threads.turn_grace_seconds' => 1]);

    $this->sandbox = new FakeSandboxManager;
    app()->instance(IncusSandboxManager::class, $this->sandbox);
    $this->streams = app(BrokerStreams::class);
    $this->sentTo = fn (string $channel): array => array_values(array_column(array_filter($this->streams->sent, fn (array $entry): bool => $entry['channel'] === $channel), 'command'));

    $this->task = YakTask::factory()->running()->create(['mode' => TaskMode::Review, 'repo' => 'acme/widgets']);
    $this->account = ClaudeAccount::factory()->system()->create();
    $this->run = TaskRun::factory()->create(['yak_task_id' => $this->task->id, 'finished_at' => null, 'outcome' => null]);
    RunContext::set($this->run->id);

    $this->channel = 'runs:' . $this->run->id;
    $this->makeRequest = fn (int $timeoutSeconds = 60, string $containerName = 'yak-review-1'): AgentRunRequest => new AgentRunRequest(
        prompt: 'Review this pull request',
        systemPrompt: 'You are Yak',
        containerName: $containerName,
        timeoutSeconds: $timeoutSeconds,
        maxBudgetUsd: 5.0,
        maxTurns: 50,
        model: 'sonnet',
        task: $this->task,
        account: $this->account,
    );
    $this->feed = function (string $fixture, ?callable $transform = null): void {
        $sequence = 0;

        foreach (file(base_path("tests/Fixtures/runner-streams/{$fixture}.jsonl"), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $raw) {
            $line = json_decode($raw, true);

            if (isset($line['fixture'])) {
                continue;
            }

            $line = $transform === null ? $line : $transform($line);
            $this->streams->pushOut($this->channel, 1, ++$sequence, $line, fromBroker: str_starts_with((string) ($line['type'] ?? ''), 'broker'));
        }
    };
});

afterEach(fn () => RunContext::clear());

it('returns the result of a natural turn end and writes only start, turn and end', function () {
    ($this->feed)('natural-turn-end');

    $result = app(BrokerAgentRunner::class)->run(($this->makeRequest)());

    expect($result->isError)->toBeFalse()
        ->and($result->resultSummary)->toBe('scrubbed result 2')
        ->and($result->costUsd)->toBeGreaterThan(0.0)
        ->and(array_column(($this->sentTo)($this->channel), 'type'))->toBe(['start_runner', 'turn', 'end'])
        ->and(array_unique(array_column($this->streams->sent, 'channel')))->toBe([$this->channel])
        ->and($this->streams->channels('runs:'))->toBe([]);
});

it('runs on the channel of the sandbox server and gives its broker the plain container name', function () {
    $this->channel = "runs:{$this->run->id}@runner-1";
    ($this->feed)('natural-turn-end');
    $request = new AgentRunRequest(
        prompt: 'Review this pull request',
        systemPrompt: 'You are Yak',
        containerName: 'runner-1:task-5',
        timeoutSeconds: 60,
        maxBudgetUsd: 5.0,
        maxTurns: 50,
        model: 'sonnet',
        task: $this->task,
        account: $this->account,
    );

    $result = app(BrokerAgentRunner::class)->run($request);

    expect($result->isError)->toBeFalse()
        ->and(array_unique(array_column($this->streams->sent, 'channel')))->toBe([$this->channel])
        ->and(($this->sentTo)($this->channel)[0]['container'])->toBe('task-5');
});

it('handles a runner line that arrives twice once', function () {
    $sequence = 0;

    foreach (file(base_path('tests/Fixtures/runner-streams/natural-turn-end.jsonl'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $raw) {
        $line = json_decode($raw, true);

        if (isset($line['fixture'])) {
            continue;
        }

        $sequence++;
        $isBroker = str_starts_with((string) ($line['type'] ?? ''), 'broker');
        $sent[] = $isBroker ? null : $line['type'];
        $this->streams->pushOut($this->channel, 1, $sequence, $line, fromBroker: $isBroker);
        $this->streams->pushOut($this->channel, 1, $sequence, $line, fromBroker: $isBroker);
    }

    $seen = [];
    $request = new AgentRunRequest(
        prompt: 'Review this pull request',
        systemPrompt: 'You are Yak',
        containerName: 'yak-review-1',
        timeoutSeconds: 60,
        maxBudgetUsd: 5.0,
        maxTurns: 50,
        model: 'sonnet',
        task: $this->task,
        account: $this->account,
        onStreamLine: function (array $line) use (&$seen): void {
            $seen[] = $line['type'];
        },
    );

    $result = app(BrokerAgentRunner::class)->run($request);

    expect($result->isError)->toBeFalse()
        ->and($seen)->toBe(array_values(array_filter($sent)));
});

it('delivers the runner bundle to the sandbox before starting a one-shot runner', function () {
    $bundle = sys_get_temp_dir() . '/runner-bundle-' . uniqid();
    mkdir($bundle);
    foreach (['deps', 'src'] as $part) {
        file_put_contents("{$bundle}/{$part}.tgz", 'tarball');
        file_put_contents("{$bundle}/{$part}.version", 'abc123');
    }
    config(['yak.sandbox.runner_bundle_path' => $bundle]);
    ($this->feed)('natural-turn-end');

    app(BrokerAgentRunner::class)->run(($this->makeRequest)());

    array_map('unlink', glob("{$bundle}/*"));
    rmdir($bundle);

    expect($this->sandbox->commandsMatching('.deps-version 2>/dev/null'))->toHaveCount(1)
        ->and($this->sandbox->commandsMatching('yak-runner.new'))->toHaveCount(1);
});

it('revokes the placeholder and frees the slot after success', function () {
    ($this->feed)('natural-turn-end');

    app(BrokerAgentRunner::class)->run(($this->makeRequest)());

    $command = ($this->sentTo)($this->channel)[0];

    expect(app(AuthProxyPlaceholders::class)->resolve($command['start']['placeholder'], '10.0.0.7'))->toBeNull()
        ->and($this->run->fresh()->account_slot_held_at)->toBeNull();
});

it('revokes the placeholder and frees the slot when the run throws', function () {
    $this->streams->failReads = true;

    expect(fn () => app(BrokerAgentRunner::class)->run(($this->makeRequest)()))->toThrow(RuntimeException::class);

    $placeholder = ($this->sentTo)($this->channel)[0]['start']['placeholder'];

    expect(app(AuthProxyPlaceholders::class)->resolve($placeholder, '10.0.0.7'))->toBeNull()
        ->and($this->run->fresh()->account_slot_held_at)->toBeNull()
        ->and(array_column(($this->sentTo)($this->channel), 'type'))->toBe(['start_runner', 'turn', 'end']);
});

it('starts the runner as the sandbox yak user (uid 1001; 1000 is the image ubuntu user and cannot read /home/yak)', function () {
    ($this->feed)('natural-turn-end');

    app(BrokerAgentRunner::class)->run(($this->makeRequest)());

    expect(($this->sentTo)($this->channel)[0])->toMatchArray(['type' => 'start_runner', 'uid' => 1001, 'cwd' => '/workspace']);
});

it('starts the runner without Yak tools, because nothing answers them in a run without a thread', function () {
    ($this->feed)('natural-turn-end');

    app(BrokerAgentRunner::class)->run(($this->makeRequest)());

    expect(($this->sentTo)($this->channel)[0]['start']['yakTools'])->toBeFalse();
});

it('returns a failure for a usage limit and tells the owner of the account', function () {
    ($this->feed)('usage-limit');
    $this->mock(UsageLimitNotice::class)->shouldReceive('send')->once()->withArgs(fn (ClaudeAccount $account): bool => $account->is($this->account));

    $result = app(BrokerAgentRunner::class)->run(($this->makeRequest)());

    expect($result->isError)->toBeTrue()
        ->and($result->resultSummary)->toContain('usage limit')
        ->and($this->account->fresh()->usage_limit_resets_at)->not->toBeNull()
        ->and($this->account->fresh()->usage_limit_model)->not->toBeNull();
});

it('keeps what a run used when it dies at a usage limit', function () {
    ($this->feed)('usage-limit', fn (array $line): array => ($line['type'] ?? null) === 'result' ? [...$line, 'total_cost_usd' => 6.34] : $line);

    $result = app(BrokerAgentRunner::class)->run(($this->makeRequest)());

    expect($result->isError)->toBeTrue()
        ->and($result->failureCategory())->toBe('usage_limit')
        ->and($result->costUsd)->toBe(6.34);
});

it('names the reset time the account last reported when the run brings none', function () {
    $this->travelTo('2026-12-18 15:46:00');
    ClaudeAccountUsageSample::factory()->for($this->account)->fiveHour()->create([
        'utilisation' => 1.0,
        'status' => 'rejected',
        'resets_at' => CarbonImmutable::parse('2026-12-18 17:30:00'),
    ]);
    ($this->feed)('usage-limit', fn (array $line): array => $line['type'] === 'rate_limit_event' ? ['type' => 'system', 'subtype' => 'status'] : $line);

    $result = app(BrokerAgentRunner::class)->run(($this->makeRequest)());

    expect($result->classifiedStop?->summary)->toContain('The limit resets at 17:30 UTC.');
});

it('marks the account invalid when authentication fails', function () {
    ($this->feed)('authentication-failed');

    $result = app(BrokerAgentRunner::class)->run(($this->makeRequest)());

    expect($result->isError)->toBeTrue()
        ->and($this->account->fresh()->status)->toBe(ClaudeAccountStatus::Invalid);
});

it('stops in plain words and keeps the account valid when the auth proxy refuses the placeholder', function () {
    ($this->feed)('proxy-refused-placeholder');

    $result = app(BrokerAgentRunner::class)->run(($this->makeRequest)());

    expect($result->isError)->toBeTrue()
        ->and($result->stop()->summary)->toBe('Claude refused the credentials Yak gave this run.')
        ->and($this->account->fresh()->status)->not->toBe(ClaudeAccountStatus::Invalid);
});

it('fails when the runner exits before the turn ends', function () {
    ($this->feed)('runner-exit-mid-turn');

    $result = app(BrokerAgentRunner::class)->run(($this->makeRequest)());

    expect($result->isError)->toBeTrue()
        ->and($result->resultSummary)->toContain('exited before the turn ended');
});

it('names the runner error when the runner exits without a result', function () {
    $this->streams->pushOut($this->channel, 1, 1, ['type' => 'runner', 'event' => 'started']);
    $this->streams->pushOut($this->channel, 1, 2, ['type' => 'runner', 'event' => 'error', 'error' => "Error: Claude Code process exited with code 1\n    at sdk.mjs:1:1"]);
    $this->streams->pushOut($this->channel, 1, 3, ['type' => 'broker.runner_exited', 'event' => 'runner_exited', 'exit_code' => 1], fromBroker: true);

    $result = app(BrokerAgentRunner::class)->run(($this->makeRequest)(30));

    expect($result->isError)->toBeTrue()
        ->and($result->resultSummary)->toContain('exited before the turn ended (exit code 1): Error: Claude Code process exited with code 1')
        ->and($result->resultSummary)->not->toContain('sdk.mjs');
});

it('tells a runner that was killed from outside from one that broke', function (int $exitCode, ?string $error, string $category) {
    if ($error !== null) {
        $this->streams->pushOut($this->channel, 1, 1, ['type' => 'runner', 'event' => 'error', 'error' => $error]);
    }
    $this->streams->pushOut($this->channel, 1, 2, ['type' => 'broker.runner_exited', 'event' => 'runner_exited', 'exit_code' => $exitCode], fromBroker: true);

    $result = app(BrokerAgentRunner::class)->run(($this->makeRequest)(30));

    expect($result->isError)->toBeTrue()
        ->and($result->failureCategory())->toBe($category);
})->with([
    'killed' => [137, null, AgentRunResult::RUNNER_KILLED],
    'crashed' => [1, null, 'agent_error'],
    'killed after its own error' => [137, 'Error: broken', 'agent_error'],
]);

it('writes kill when the run times out', function () {
    $this->streams->pushOut($this->channel, 1, 1, ['type' => 'runner', 'event' => 'started']);

    $result = app(BrokerAgentRunner::class)->run(($this->makeRequest)(5));

    expect($result->isError)->toBeTrue()
        ->and($result->resultSummary)->toContain('timed out')
        ->and(array_column(($this->sentTo)($this->channel), 'type'))->toBe(['start_runner', 'turn', 'kill', 'end']);
});

it('uses the repository unattended account before the global account', function () {
    $unattended = ClaudeAccount::factory()->system()->create(['is_default' => false]);
    ClaudeAccountRoute::factory()->create(['repo' => 'acme/widgets', 'claude_account_id' => $unattended->id]);
    ($this->feed)('natural-turn-end');

    $request = ($this->makeRequest)();
    $request = new AgentRunRequest(...[...get_object_vars($request), 'account' => null]);

    app(BrokerAgentRunner::class)->run($request);

    expect($this->run->fresh()->claude_account_id)->toBe($unattended->id);
});

it('runs on the account that covers the shared account while the cover lasts', function () {
    $unattended = ClaudeAccount::factory()->system()->create(['is_default' => false]);
    $cover = ClaudeAccount::factory()->create();
    $unattended->forceFill(['covered_by_account_id' => $cover->id, 'covered_until' => now()->addHour()])->save();
    ClaudeAccountRoute::factory()->create(['repo' => 'acme/widgets', 'claude_account_id' => $unattended->id]);
    ($this->feed)('natural-turn-end');

    $request = ($this->makeRequest)();
    $request = new AgentRunRequest(...[...get_object_vars($request), 'account' => null]);

    app(BrokerAgentRunner::class)->run($request);

    expect($this->run->fresh()->claude_account_id)->toBe($cover->id);
});

it('stops and records the account when the routed account needs a new secret', function () {
    ClaudeAccount::factory()->system()->default()->create();
    $broken = ClaudeAccount::factory()->invalid()->create();
    ClaudeAccountRoute::factory()->create(['repo' => 'acme/widgets', 'claude_account_id' => $broken->id]);
    $request = new AgentRunRequest(...[...get_object_vars(($this->makeRequest)()), 'account' => null]);

    $result = app(BrokerAgentRunner::class)->run($request);

    expect($result->isError)->toBeTrue()
        ->and($result->failureCategory())->toBe('auth_failed')
        ->and($this->run->fresh()->claude_account_id)->toBe($broken->id)
        ->and(($this->sentTo)($this->channel))->toBe([]);
});

it('keeps the run an account stopped for the accounts page, also with telemetry off', function () {
    $broken = ClaudeAccount::factory()->invalid()->create();
    ClaudeAccountRoute::factory()->create(['repo' => 'acme/widgets', 'claude_account_id' => $broken->id]);
    $this->task->update(['external_id' => 'https://github.com/acme/widgets/pull/7', 'context' => json_encode(['pr_number' => 7])]);
    $this->run->delete();
    RunContext::set(null);

    app(BrokerAgentRunner::class)->run(new AgentRunRequest(...[...get_object_vars(($this->makeRequest)()), 'account' => null]));

    expect(app(StoppedReviews::class)->on($broken))->toBe([['repo' => 'acme/widgets', 'number' => 7]]);
});

it('fails cleanly when no account is available', function () {
    ClaudeAccount::query()->delete();
    $request = new AgentRunRequest('p', 's', 'yak-review-1', 60, 5.0, 50, 'sonnet', task: $this->task);

    $result = app(BrokerAgentRunner::class)->run($request);

    expect($result->isError)->toBeTrue()
        ->and($result->resultSummary)->toContain('No Claude account is available')
        ->and(($this->sentTo)($this->channel))->toBe([]);
});

it('throws AccountSlotUnavailable when the account has no free slot', function () {
    $this->account->update(['max_concurrent_turns' => 1]);
    TaskRun::factory()->create(['claude_account_id' => $this->account->id, 'account_slot_held_at' => now()]);

    expect(fn () => app(BrokerAgentRunner::class)->run(($this->makeRequest)()))->toThrow(AccountSlotUnavailable::class)
        ->and(($this->sentTo)($this->channel))->toBe([]);
});

it('keeps secrets out of logs, results and the runner start line', function () {
    $secret = 'sk-ant-oat01-' . str_repeat('Z', 40);
    $seenPlaceholder = null;

    ($this->feed)('natural-turn-end', function (array $line) use ($secret): array {
        if (($line['type'] ?? null) === 'assistant') {
            $line['message']['content'][0]['text'] = "found {$secret} and Bearer abcdefghijklmnopqrstuvwxyz0123456789";
        }

        if (($line['type'] ?? null) === 'result') {
            $line['result'] = "token {$secret}";
        }

        return $line;
    });

    $spy = Mockery::mock(AuthProxyPlaceholders::class)->makePartial();
    $spy->shouldReceive('issue')
        ->once()
        ->withArgs(function (string $subject, ClaudeAccount $account, string $ip, ?string $container) use (&$seenPlaceholder): bool {
            $seenPlaceholder = 'yakph-' . str_repeat('Q', 43);

            return $subject === 'run:' . $this->run->id
                && $account->is($this->account)
                && $ip === '10.0.0.7'
                && $container === 'yak-review-1';
        })
        ->andReturn('yakph-' . str_repeat('Q', 43));
    app()->instance(AuthProxyPlaceholders::class, $spy);

    $result = app(BrokerAgentRunner::class)->run(($this->makeRequest)());

    $logs = TaskLog::query()->where('yak_task_id', $this->task->id)->get()->map(fn (TaskLog $log) => $log->message . json_encode($log->metadata))->implode("\n");
    $commands = json_encode(($this->sentTo)($this->channel));

    expect($seenPlaceholder)->not->toBeNull()
        ->and($logs)->not->toContain($secret)->not->toContain('abcdefghijklmnopqrstuvwxyz0123456789')
        ->and($result->resultSummary)->toBe('token [redacted]')
        ->and(TaskLog::query()->where('message', 'like', '%[redacted]%')->exists())->toBeTrue()
        ->and($commands)->toContain('yakph-' . str_repeat('Q', 43))->not->toContain($this->account->secret);
});

it('forwards agent definitions with resolved models in the start payload', function () {
    ($this->feed)('natural-turn-end');
    $definition = ['description' => 'd', 'prompt' => 'p', 'model' => 'fable', 'tools' => ['Read'], 'maxTurns' => 80];
    $request = new AgentRunRequest(...[...get_object_vars(($this->makeRequest)()), 'agents' => ['review-logic' => $definition]]);

    app(BrokerAgentRunner::class)->run($request);

    expect(($this->sentTo)($this->channel)[0]['start']['agents'])->toBe([
        'review-logic' => [...$definition, 'model' => app(ClaudeModelCatalog::class)->resolve('fable')],
    ]);
});

it('omits the agents key when the request has none', function () {
    ($this->feed)('natural-turn-end');

    app(BrokerAgentRunner::class)->run(($this->makeRequest)());

    expect(array_key_exists('agents', ($this->sentTo)($this->channel)[0]['start']))->toBeFalse();
});

it("does not count a specialist's own steps towards the turn limit when the run has agents", function () {
    config(['yak.max_turns' => 3]);
    $assistant = fn (array $extra = []): array => ['type' => 'assistant', 'message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'step']]], ...$extra];
    $lines = [
        ...array_fill(0, 5, $assistant(['parent_tool_use_id' => 'toolu_1'])),
        ...array_fill(0, 2, $assistant(['agent_id' => 'agent_1'])),
        $assistant(),
        $assistant(),
        ['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'result' => 'done', 'total_cost_usd' => 0.1, 'session_id' => 's'],
    ];

    foreach ($lines as $index => $line) {
        $this->streams->pushOut($this->channel, 1, $index + 1, $line);
    }

    $request = new AgentRunRequest(...[...get_object_vars(($this->makeRequest)()), 'agents' => ['a' => ['description' => 'd', 'prompt' => 'p', 'model' => 'fable', 'tools' => [], 'maxTurns' => 1]]]);
    $result = app(BrokerAgentRunner::class)->run($request);

    expect($result->isError)->toBeFalse()
        ->and(array_column(($this->sentTo)($this->channel), 'type'))->toBe(['start_runner', 'turn', 'end']);
});

it('counts every assistant step towards the turn limit when the run has no agents', function () {
    config(['yak.max_turns' => 3]);
    $assistant = fn (array $extra = []): array => ['type' => 'assistant', 'message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'step']]], ...$extra];

    foreach ([$assistant(['parent_tool_use_id' => 'toolu_1']), $assistant(['agent_id' => 'agent_1']), $assistant()] as $index => $line) {
        $this->streams->pushOut($this->channel, 1, $index + 1, $line);
    }

    $result = app(BrokerAgentRunner::class)->run(($this->makeRequest)());

    expect($result->isError)->toBeTrue()
        ->and($result->resultSummary)->toContain('3 steps');
});

it('keeps the agents through withoutResume and withStagedAttachments', function () {
    $request = new AgentRunRequest(...[...get_object_vars(($this->makeRequest)()), 'agents' => ['a' => ['description' => 'd', 'prompt' => 'p', 'model' => 'fable', 'tools' => [], 'maxTurns' => 1]]]);

    expect($request->withoutResume()->agents)->toBe($request->agents)
        ->and($request->withStagedAttachments('x')->agents)->toBe($request->agents);
});

it('stops a runaway run at the assistant turn limit', function () {
    config(['yak.max_turns' => 3]);

    foreach (range(1, 3) as $sequence) {
        $this->streams->pushOut($this->channel, 1, $sequence, ['type' => 'assistant', 'message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => "step {$sequence}"]]]]);
    }

    $result = app(BrokerAgentRunner::class)->run(($this->makeRequest)());

    expect($result->isError)->toBeTrue()
        ->and($result->resultSummary)->toContain('3 steps')
        ->and(array_column(($this->sentTo)($this->channel), 'type'))->toBe(['start_runner', 'turn', 'interrupt', 'kill', 'end'])
        ->and($this->run->fresh()->account_slot_held_at)->toBeNull();
});

it('stops a run that exceeds the wall clock', function () {
    config(['yak.threads.turn_wall_clock_minutes' => 1]);
    $this->streams->pushOut($this->channel, 1, 1, ['type' => 'runner', 'event' => 'started']);

    $result = app(BrokerAgentRunner::class)->run(($this->makeRequest)(7200));

    expect($result->isError)->toBeTrue()
        ->and($result->resultSummary)->toContain('1 minutes')
        ->and(array_column(($this->sentTo)($this->channel), 'type'))->toBe(['start_runner', 'turn', 'interrupt', 'kill', 'end']);
});

it('records a heartbeat while awaiting and a deadline equal to the request timeout', function () {
    $started = now();
    $seen = [];
    Sleep::whenFakingSleep(function () use (&$seen) {
        $seen = $this->run->fresh()->only(['oneshot_heartbeat_at', 'oneshot_deadline_at']);
    });

    app(BrokerAgentRunner::class)->run(($this->makeRequest)(5));

    expect($seen['oneshot_heartbeat_at'])->not->toBeNull()
        ->and($seen['oneshot_deadline_at']->diffInSeconds($started, true))->toBeBetween(4, 6);
});

it('does not forward budget or turn limits to the runner', function () {
    ($this->feed)('natural-turn-end');

    app(BrokerAgentRunner::class)->run(($this->makeRequest)());

    expect(($this->sentTo)($this->channel)[0]['start'])->not->toHaveKeys(['maxBudgetUsd', 'maxTurns']);
});

it('names the operator variables the runner forwards to Claude', function () {
    config(['yak.agent_passthrough_env' => 'NODE_AUTH_TOKEN, COMPOSER_AUTH']);
    ($this->feed)('natural-turn-end');

    app(BrokerAgentRunner::class)->run(($this->makeRequest)());

    $start = collect(($this->sentTo)($this->channel))->firstWhere('type', 'start_runner');
    expect($start['start']['passthroughEnv'])->toBe(['NODE_AUTH_TOKEN', 'COMPOSER_AUTH']);
});

it('hands every runner line to the stream observer, redacted as the handler sees it', function () {
    $secret = 'sk-ant-oat01-' . str_repeat('Z', 40);
    $expected = 0;

    foreach (file(base_path('tests/Fixtures/runner-streams/natural-turn-end.jsonl'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $raw) {
        $line = json_decode($raw, true);
        $expected += isset($line['fixture']) || str_starts_with((string) ($line['type'] ?? ''), 'broker') ? 0 : 1;
    }

    ($this->feed)('natural-turn-end', function (array $line) use ($secret): array {
        if (($line['type'] ?? null) === 'assistant') {
            $line['message']['content'][0]['text'] = "found {$secret}";
        }

        return $line;
    });
    $seen = [];
    $base = ($this->makeRequest)();
    $request = new AgentRunRequest(
        prompt: $base->prompt, systemPrompt: $base->systemPrompt, containerName: $base->containerName,
        timeoutSeconds: $base->timeoutSeconds, maxBudgetUsd: $base->maxBudgetUsd, maxTurns: $base->maxTurns,
        model: $base->model, task: $base->task, account: $base->account,
        onStreamLine: function (array $line) use (&$seen): void {
            $seen[] = $line;
        },
    );

    $result = app(BrokerAgentRunner::class)->run($request);
    $encoded = json_encode($seen, JSON_THROW_ON_ERROR);

    expect($result->isError)->toBeFalse()
        ->and($seen)->toHaveCount($expected)
        ->and($encoded)->not->toContain($secret)
        ->and($encoded)->toContain('[redacted]');
});

it('keeps the run result when the stream observer throws', function () {
    ($this->feed)('natural-turn-end');
    $base = ($this->makeRequest)();
    $request = new AgentRunRequest(
        prompt: $base->prompt, systemPrompt: $base->systemPrompt, containerName: $base->containerName,
        timeoutSeconds: $base->timeoutSeconds, maxBudgetUsd: $base->maxBudgetUsd, maxTurns: $base->maxTurns,
        model: $base->model, task: $base->task, account: $base->account,
        onStreamLine: fn (array $line) => throw new RuntimeException('observer broke'),
    );

    $result = app(BrokerAgentRunner::class)->run($request);

    expect($result->isError)->toBeFalse()
        ->and($result->resultSummary)->toBe('scrubbed result 2')
        ->and(TaskLog::where('yak_task_id', $this->task->id)->where('message', 'A stream observer failed')->count())->toBe(1);
});

/** The server gives no reading in the given seconds of the run. */
function oneShotServerSilentBetween(int $from, int $until): void
{
    $startedAt = CarbonImmutable::now();
    test()->partialMock(SandboxServers::class)->shouldReceive('reading')->andReturnUsing(function () use ($startedAt, $from, $until): ?HostReading {
        $second = $startedAt->diffInSeconds(CarbonImmutable::now());

        return $second >= $from && $second < $until ? null : new HostReading(now()->getTimestamp(), 1, 1, 0.0, 1, 0, 1);
    });
}

it('stops a run whose server gives no reading for 120 seconds, and gives back the slot and the placeholder', function () {
    $this->freezeSecond();
    $this->channel = "runs:{$this->run->id}@runner-1";
    $startedAt = CarbonImmutable::now();
    oneShotServerSilentBetween(45, 9999);

    expect(fn () => app(BrokerAgentRunner::class)->run(($this->makeRequest)(1000, 'runner-1:task-5')))->toThrow(SandboxServerUnreachable::class);

    $sent = ($this->sentTo)($this->channel);
    // The last reading was seen at 30 seconds.
    expect((int) $startedAt->diffInSeconds(CarbonImmutable::now()))->toBe(150)
        ->and(array_column($sent, 'type'))->toBe(['start_runner', 'turn', 'kill', 'end'])
        ->and(app(AuthProxyPlaceholders::class)->resolve($sent[0]['start']['placeholder'], '10.0.0.7'))->toBeNull()
        ->and($this->run->fresh()->account_slot_held_at)->toBeNull();
});

it('goes on after a server gave no reading for 60 seconds, twice', function () {
    $this->freezeSecond();
    $startedAt = CarbonImmutable::now();
    $silent = fn (int $second): bool => ($second >= 45 && $second < 105) || ($second >= 130 && $second < 190);
    $this->partialMock(SandboxServers::class)->shouldReceive('reading')
        ->andReturnUsing(fn (): ?HostReading => $silent((int) $startedAt->diffInSeconds(CarbonImmutable::now())) ? null : new HostReading(now()->getTimestamp(), 1, 1, 0.0, 1, 0, 1));

    $result = app(BrokerAgentRunner::class)->run(($this->makeRequest)(240, 'runner-1:task-5'));

    expect($result->resultSummary)->toContain('timed out after 240 seconds');
});

it('never asks for readings on the main server', function () {
    $this->partialMock(SandboxServers::class)->shouldNotReceive('reading');

    expect(app(BrokerAgentRunner::class)->run(($this->makeRequest)(200))->resultSummary)->toContain('timed out');
});

it('throws when the agent process on a runner server ends without a word', function () {
    $this->channel = "runs:{$this->run->id}@runner-1";
    ($this->feed)('runner-exit-mid-turn');

    expect(fn () => app(BrokerAgentRunner::class)->run(($this->makeRequest)(60, 'runner-1:task-5')))->toThrow(SandboxCommandFailed::class, 'exited before the turn ended');
});
