<?php

use App\Agents\BrokerAgentRunner;
use App\DataTransferObjects\AgentRunRequest;
use App\DataTransferObjects\HostReading;
use App\Enums\ClaudeAccountStatus;
use App\Enums\TaskMode;
use App\Enums\TaskRunKind;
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
    // Each empty poll passes 5 seconds, so a timeout needs few rounds of the loop.
    Sleep::whenFakingSleep(fn () => $this->travel(4900)->milliseconds());

    config(['yak.threads.turn_grace_seconds' => 1]);

    $this->sandbox = new FakeSandboxManager;
    app()->instance(IncusSandboxManager::class, $this->sandbox);
    $this->streams = app(BrokerStreams::class);
    $this->sent = fn (): array => array_column($this->streams->sent, 'command');
    $this->types = fn (): array => array_column(($this->sent)(), 'type');

    $this->task = YakTask::factory()->running()->create(['mode' => TaskMode::Review, 'repo' => 'acme/widgets']);
    $this->account = ClaudeAccount::factory()->system()->create();
    $this->run = TaskRun::factory()->create(['yak_task_id' => $this->task->id, 'finished_at' => null, 'outcome' => null]);
    RunContext::set($this->run->id);

    $this->channel = 'runs:' . $this->run->id;
    $this->makeRequest = fn (array $with = []): AgentRunRequest => new AgentRunRequest(...[
        'prompt' => 'Review this pull request',
        'systemPrompt' => 'You are Yak',
        'containerName' => 'yak-review-1',
        'timeoutSeconds' => 60,
        'maxBudgetUsd' => 5.0,
        'maxTurns' => 50,
        'model' => 'sonnet',
        'task' => $this->task,
        'account' => $this->account,
        ...$with,
    ]);
    $this->go = fn (array $with = []) => app(BrokerAgentRunner::class)->run(($this->makeRequest)($with));
    $this->push = function (array $lines): void {
        foreach ($lines as $index => $line) {
            $this->streams->pushOut($this->channel, 1, $index + 1, $line, fromBroker: str_starts_with((string) ($line['type'] ?? ''), 'broker'));
        }
    };
    $this->lines = fn (string $fixture): array => array_values(array_filter(
        array_map(fn (string $raw): array => json_decode($raw, true), file(base_path("tests/Fixtures/runner-streams/{$fixture}.jsonl"), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)),
        fn (array $line): bool => ! isset($line['fixture']),
    ));
    $this->feed = fn (string $fixture, ?callable $transform = null) => ($this->push)(array_map($transform ?? fn (array $line): array => $line, ($this->lines)($fixture)));
    $this->step = fn (array $extra = []): array => ['type' => 'assistant', 'message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'step']]], ...$extra];
});

afterEach(fn () => RunContext::clear());

it('runs one turn through the broker and gives back the slot and the placeholder', function () {
    config(['yak.agent_passthrough_env' => 'NODE_AUTH_TOKEN, COMPOSER_AUTH']);
    ($this->feed)('natural-turn-end');

    $result = ($this->go)();
    $start = ($this->sent)()[0];

    expect($result->isError)->toBeFalse()
        ->and($result->resultSummary)->toBe('scrubbed result 2')
        ->and($result->costUsd)->toBeGreaterThan(0.0)
        ->and(($this->types)())->toBe(['start_runner', 'turn', 'end'])
        ->and(array_unique(array_column($this->streams->sent, 'channel')))->toBe([$this->channel])
        ->and($this->streams->channels('runs:'))->toBe([])
        // uid 1001 is the yak user; 1000 is the image's ubuntu user, which cannot read /home/yak
        ->and($start)->toMatchArray(['type' => 'start_runner', 'uid' => 1001, 'cwd' => '/workspace'])
        // Nothing answers Yak's tools in a run without a thread.
        ->and($start['start']['yakTools'])->toBeFalse()
        ->and($start['start']['passthroughEnv'])->toBe(['NODE_AUTH_TOKEN', 'COMPOSER_AUTH'])
        ->and($start['start'])->not->toHaveKeys(['maxBudgetUsd', 'maxTurns', 'agents'])
        ->and(app(AuthProxyPlaceholders::class)->resolve($start['start']['placeholder'], '10.0.0.7'))->toBeNull()
        ->and($this->run->fresh()->account_slot_held_at)->toBeNull()
        ->and($this->run->fresh()->claude_account_id)->toBe($this->account->id);
});

it('runs on the channel of the sandbox server and gives its broker the plain container name', function () {
    $this->channel = "runs:{$this->run->id}@runner-1";
    ($this->feed)('natural-turn-end');

    $result = ($this->go)(['containerName' => 'runner-1:task-5']);

    expect($result->isError)->toBeFalse()
        ->and(array_unique(array_column($this->streams->sent, 'channel')))->toBe([$this->channel])
        ->and(($this->sent)()[0]['container'])->toBe('task-5');
});

it('delivers the runner bundle to the sandbox before starting the runner', function () {
    $bundle = sys_get_temp_dir() . '/runner-bundle-' . uniqid();
    mkdir($bundle);
    foreach (['deps', 'src'] as $part) {
        file_put_contents("{$bundle}/{$part}.tgz", 'tarball');
        file_put_contents("{$bundle}/{$part}.version", 'abc123');
    }
    config(['yak.sandbox.runner_bundle_path' => $bundle]);
    ($this->feed)('natural-turn-end');

    ($this->go)();

    array_map('unlink', glob("{$bundle}/*"));
    rmdir($bundle);

    expect($this->sandbox->commandsMatching('.deps-version 2>/dev/null'))->toHaveCount(1)
        ->and($this->sandbox->commandsMatching('yak-runner.new'))->toHaveCount(1);
});

it('hands each runner line to the observer once, redacted, also when it arrives twice', function () {
    $secret = 'sk-ant-oat01-' . str_repeat('Z', 40);
    $lines = ($this->lines)('natural-turn-end');
    // A runner line that poses as the broker's is dropped.
    $this->streams->pushOut($this->channel, 1, 1, ['type' => 'broker.runner_exited']);
    $sequence = 1;
    foreach ($lines as $line) {
        if (($line['type'] ?? null) === 'assistant') {
            $line['message']['content'][0]['text'] = "found {$secret}";
        }
        $sequence++;
        $fromBroker = str_starts_with((string) ($line['type'] ?? ''), 'broker');
        $this->streams->pushOut($this->channel, 1, $sequence, $line, fromBroker: $fromBroker);
        $this->streams->pushOut($this->channel, 1, $sequence, $line, fromBroker: $fromBroker);
    }
    $seen = [];

    $result = ($this->go)(['onStreamLine' => function (array $line) use (&$seen): void {
        $seen[] = $line;
    }]);
    $runnerTypes = array_values(array_filter(array_column($lines, 'type'), fn (string $type): bool => ! str_starts_with($type, 'broker')));

    expect($result->isError)->toBeFalse()
        ->and(array_column($seen, 'type'))->toBe($runnerTypes)
        ->and(json_encode($seen))->not->toContain($secret)->toContain('[redacted]');
});

it('keeps the run result when the observer throws, and warns once', function () {
    ($this->feed)('natural-turn-end');

    $result = ($this->go)(['onStreamLine' => fn (array $line) => throw new RuntimeException('observer broke')]);

    expect($result->isError)->toBeFalse()
        ->and($result->resultSummary)->toBe('scrubbed result 2')
        ->and(TaskLog::where('message', 'A stream observer failed')->count())->toBe(1);
});

it('binds the placeholder to the run and the sandbox, and keeps secrets out of logs, results and the start line', function () {
    $secret = 'sk-ant-oat01-' . str_repeat('Z', 40);
    $placeholder = 'yakph-' . str_repeat('Q', 43);
    ($this->feed)('natural-turn-end', function (array $line) use ($secret): array {
        if (($line['type'] ?? null) === 'assistant') {
            $line['message']['content'][0]['text'] = "found {$secret} and Bearer abcdefghijklmnopqrstuvwxyz0123456789";
        }

        return ($line['type'] ?? null) === 'result' ? [...$line, 'result' => "token {$secret}"] : $line;
    });
    $spy = Mockery::mock(AuthProxyPlaceholders::class)->makePartial();
    $spy->shouldReceive('issue')->once()
        ->withArgs(fn (string $subject, ClaudeAccount $account, string $ip, ?string $container): bool => $subject === 'run:' . $this->run->id
            && $account->is($this->account) && $ip === '10.0.0.7' && $container === 'yak-review-1')
        ->andReturn($placeholder);
    app()->instance(AuthProxyPlaceholders::class, $spy);

    $result = ($this->go)();
    $logs = TaskLog::all()->map(fn (TaskLog $log) => $log->message . json_encode($log->metadata))->implode("\n");

    expect($logs)->toContain('[redacted]')->not->toContain($secret)->not->toContain('abcdefghijklmnopqrstuvwxyz0123456789')
        ->and($result->resultSummary)->toBe('token [redacted]')
        ->and(json_encode(($this->sent)()))->toContain($placeholder)->not->toContain($this->account->secret);
});

it('ends the runner, revokes the placeholder and frees the slot when the run throws', function () {
    $this->streams->failReads = true;

    expect(fn () => ($this->go)())->toThrow(RuntimeException::class, 'Redis went away')
        ->and(($this->types)())->toBe(['start_runner', 'turn', 'end'])
        ->and(app(AuthProxyPlaceholders::class)->resolve(($this->sent)()[0]['start']['placeholder'], '10.0.0.7'))->toBeNull()
        ->and($this->run->fresh()->account_slot_held_at)->toBeNull();
});

it('returns a failure for a usage limit, keeps what the run used and tells the owner of the account', function () {
    ($this->feed)('usage-limit', fn (array $line): array => ($line['type'] ?? null) === 'result' ? [...$line, 'total_cost_usd' => 6.34] : $line);
    $this->mock(UsageLimitNotice::class)->shouldReceive('send')->once()->withArgs(fn (ClaudeAccount $account): bool => $account->is($this->account));

    $result = ($this->go)();

    expect($result->isError)->toBeTrue()
        ->and($result->resultSummary)->toContain('usage limit')
        ->and($result->failureCategory())->toBe('usage_limit')
        ->and($result->costUsd)->toBe(6.34)
        ->and($this->account->fresh()->usage_limit_resets_at)->not->toBeNull()
        ->and($this->account->fresh()->usage_limit_model)->toBe('sonnet');
});

it('names the reset time the account last reported when the run brings none', function () {
    $this->travelTo('2026-12-18 15:46:00');
    ClaudeAccountUsageSample::factory()->for($this->account)->fiveHour()->create([
        'utilisation' => 1.0,
        'status' => 'rejected',
        'resets_at' => CarbonImmutable::parse('2026-12-18 17:30:00'),
    ]);
    ($this->feed)('usage-limit', fn (array $line): array => $line['type'] === 'rate_limit_event' ? ['type' => 'system', 'subtype' => 'status'] : $line);

    expect(($this->go)()->classifiedStop?->summary)->toContain('The limit resets at 17:30 UTC.');
});

it('marks the account invalid only when Claude itself rejects its secret', function (string $fixture, bool $isInvalid, string $summary) {
    ($this->feed)($fixture);

    $result = ($this->go)();

    expect($result->isError)->toBeTrue()
        ->and($result->stop()->summary)->toContain($summary)
        ->and($this->account->fresh()->status === ClaudeAccountStatus::Invalid)->toBe($isInvalid);
})->with([
    'authentication failed' => ['authentication-failed', true, 'Claude rejected'],
    'the auth proxy refuses the placeholder' => ['proxy-refused-placeholder', false, 'Claude refused the credentials Yak gave this run.'],
]);

it('fails when the runner exits before the turn ends, naming the runner error', function (?string $error, string $summary) {
    ($this->push)([
        ['type' => 'runner', 'event' => 'started'],
        ...($error === null ? [] : [['type' => 'runner', 'event' => 'error', 'error' => $error]]),
        ['type' => 'broker.runner_exited', 'event' => 'runner_exited', 'exit_code' => 1],
    ]);

    $result = ($this->go)();

    expect($result->isError)->toBeTrue()
        ->and($result->resultSummary)->toBe($summary);
})->with([
    'without a word' => [null, 'The agent runner exited before the turn ended (exit code 1)'],
    'with an error' => ["Error: Claude Code process exited with code 1\n    at sdk.mjs:1:1", 'The agent runner exited before the turn ended (exit code 1): Error: Claude Code process exited with code 1'],
]);

it('throws when the agent process on a runner server ends without a word', function () {
    $this->channel = "runs:{$this->run->id}@runner-1";
    ($this->feed)('runner-exit-mid-turn');

    expect(fn () => ($this->go)(['containerName' => 'runner-1:task-5']))->toThrow(SandboxCommandFailed::class, 'exited before the turn ended');
});

it('kills the runner at the request timeout, with a heartbeat and a deadline while it waits', function () {
    $startedAt = now();
    $seen = [];
    Sleep::whenFakingSleep(function () use (&$seen): void {
        $seen = $this->run->fresh()->only(['oneshot_heartbeat_at', 'oneshot_deadline_at']);
    });
    ($this->push)([['type' => 'runner', 'event' => 'started']]);

    $result = ($this->go)(['timeoutSeconds' => 5]);

    expect($result->isError)->toBeTrue()
        ->and($result->resultSummary)->toBe('The agent run timed out after 5 seconds')
        ->and(($this->types)())->toBe(['start_runner', 'turn', 'kill', 'end'])
        ->and($seen['oneshot_heartbeat_at'])->not->toBeNull()
        ->and($seen['oneshot_deadline_at']->diffInSeconds($startedAt, true))->toBeBetween(4, 6);
});

it('interrupts a run at its limit', function (array $config, int $steps, string $limit) {
    config($config);
    ($this->push)(array_fill(0, $steps, ($this->step)()));

    $result = ($this->go)(['timeoutSeconds' => 7200]);

    expect($result->isError)->toBeTrue()
        ->and($result->resultSummary)->toContain($limit)
        ->and(($this->types)())->toBe(['start_runner', 'turn', 'interrupt', 'kill', 'end'])
        ->and($this->run->fresh()->account_slot_held_at)->toBeNull();
})->with([
    'assistant turns' => [['yak.max_turns' => 3], 3, '3 steps'],
    'wall clock' => [['yak.threads.turn_wall_clock_minutes' => 1], 0, '1 minutes'],
]);

it("counts a specialist's steps towards the turn limit only when the run has no agents", function (array $agents, bool $isStopped) {
    config(['yak.max_turns' => 3]);
    ($this->push)([
        ...array_fill(0, 3, ($this->step)(['parent_tool_use_id' => 'toolu_1'])),
        ...array_fill(0, 2, ($this->step)(['agent_id' => 'agent_1'])),
        ($this->step)(),
        ($this->step)(),
        ['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'result' => 'done', 'total_cost_usd' => 0.1, 'session_id' => 's'],
    ]);

    $result = ($this->go)(['agents' => $agents]);

    expect($result->isError)->toBe($isStopped);
})->with([
    'with agents' => [['a' => ['description' => 'd', 'prompt' => 'p', 'model' => 'fable', 'tools' => [], 'maxTurns' => 1]], false],
    'without agents' => [[], true],
]);

it('forwards agent definitions with resolved models in the start payload', function () {
    ($this->feed)('natural-turn-end');
    $definition = ['description' => 'd', 'prompt' => 'p', 'model' => 'fable', 'tools' => ['Read'], 'maxTurns' => 80];

    ($this->go)(['agents' => ['review-logic' => $definition]]);

    expect(($this->sent)()[0]['start']['agents'])->toBe([
        'review-logic' => [...$definition, 'model' => app(ClaudeModelCatalog::class)->resolve('fable')],
    ]);
});

it('takes the account of the request, else the one the repository is routed to, or its cover', function (string $expected) {
    $routed = ClaudeAccount::factory()->system()->create(['is_default' => false]);
    $cover = ClaudeAccount::factory()->create();
    if ($expected === 'cover') {
        $routed->forceFill(['covered_by_account_id' => $cover->id, 'covered_until' => now()->addHour()])->save();
    }
    ClaudeAccountRoute::factory()->create(['repo' => 'acme/widgets', 'claude_account_id' => $routed->id]);
    ($this->feed)('natural-turn-end');

    ($this->go)($expected === 'request' ? [] : ['account' => null]);

    expect($this->run->fresh()->claude_account_id)->toBe(['request' => $this->account, 'routed' => $routed, 'cover' => $cover][$expected]->id);
})->with(['request', 'routed', 'cover']);

it('stops and records the account when the routed account needs a new secret', function () {
    ClaudeAccount::factory()->system()->default()->create();
    $broken = ClaudeAccount::factory()->invalid()->create();
    ClaudeAccountRoute::factory()->create(['repo' => 'acme/widgets', 'claude_account_id' => $broken->id]);

    $result = ($this->go)(['account' => null]);

    expect($result->isError)->toBeTrue()
        ->and($result->failureCategory())->toBe('auth_failed')
        ->and($result->stop()->summary)->toBe('Claude rejected Yak\'s account, so Yak stopped before finishing.')
        ->and($this->run->fresh()->claude_account_id)->toBe($broken->id)
        ->and(($this->sent)())->toBe([]);
});

it('fails cleanly without an account or a task', function (array $with) {
    ClaudeAccount::query()->delete();

    $result = ($this->go)($with);

    expect($result->isError)->toBeTrue()
        ->and($result->resultSummary)->toContain('No Claude account is available')
        ->and(($this->sent)())->toBe([]);
})->with([
    'no account' => [['account' => null]],
    'no task' => [['account' => null, 'task' => null]],
]);

it('throws AccountSlotUnavailable when the account has no free slot', function () {
    $this->account->update(['max_concurrent_turns' => 1]);
    TaskRun::factory()->create(['claude_account_id' => $this->account->id, 'account_slot_held_at' => now()]);
    // Telemetry off: the row the runner makes for itself goes, also when the run throws.
    $this->run->delete();
    RunContext::set(null);

    expect(fn () => ($this->go)())->toThrow(AccountSlotUnavailable::class)
        ->and(($this->sent)())->toBe([])
        ->and(TaskRun::query()->count())->toBe(1);
});

it('makes a run row for the slot when telemetry is off, and removes it after', function (TaskMode $mode, array $agents, TaskRunKind $kind) {
    $this->task->update(['mode' => $mode, 'attempts' => 2]);
    $this->run->delete();
    RunContext::set(null);
    $during = null;
    $this->streams = app(BrokerStreams::class);
    Sleep::whenFakingSleep(function () use (&$during): void {
        $during ??= TaskRun::query()->sole();
    });

    ($this->go)(['agents' => $agents, 'timeoutSeconds' => 5]);

    expect($during?->kind)->toBe($kind)
        ->and($during?->only(['attempt_number', 'job_class', 'queue', 'repo', 'source', 'mode', 'model']))->toBe([
            'attempt_number' => 2, 'job_class' => BrokerAgentRunner::class, 'queue' => 'yak-one-shots', 'repo' => 'acme/widgets',
            'source' => $this->task->source, 'mode' => $mode->value, 'model' => 'sonnet',
        ])
        ->and($during?->started_at)->not->toBeNull()
        ->and($during?->account_slot_held_at)->not->toBeNull()
        ->and(TaskRun::query()->count())->toBe(0);
})->with([
    'review' => [TaskMode::Review, [], TaskRunKind::Review],
    'deep review' => [TaskMode::Review, ['a' => ['description' => 'd', 'prompt' => 'p', 'model' => 'fable', 'tools' => [], 'maxTurns' => 1]], TaskRunKind::ReviewDeep],
    'setup' => [TaskMode::Setup, [], TaskRunKind::Setup],
]);

it('keeps the run an account stopped for the accounts page, also with telemetry off', function () {
    $broken = ClaudeAccount::factory()->invalid()->create();
    ClaudeAccountRoute::factory()->create(['repo' => 'acme/widgets', 'claude_account_id' => $broken->id]);
    $this->task->update(['external_id' => 'https://github.com/acme/widgets/pull/7', 'context' => json_encode(['pr_number' => 7])]);
    $this->run->delete();
    RunContext::set(null);

    ($this->go)(['account' => null]);

    expect(app(StoppedReviews::class)->on($broken))->toBe([['repo' => 'acme/widgets', 'number' => 7]])
        ->and(TaskRun::query()->sole()->error_subtype)->toBe('auth_failed')
        ->and(TaskRun::query()->sole()->finished_at)->not->toBeNull();
});

it('stops a run whose server gives no reading for 120 seconds, and gives back the slot and the placeholder', function () {
    $this->channel = "runs:{$this->run->id}@runner-1";
    $startedAt = CarbonImmutable::now();
    $this->partialMock(SandboxServers::class)->shouldReceive('reading')
        ->andReturnUsing(fn (): ?HostReading => $startedAt->diffInSeconds(CarbonImmutable::now()) >= 45 ? null : new HostReading(now()->getTimestamp(), 1, 1, 0.0, 1, 0, 1));

    expect(fn () => ($this->go)(['timeoutSeconds' => 1000, 'containerName' => 'runner-1:task-5']))->toThrow(SandboxServerUnreachable::class)
        // The last reading was seen at 30 seconds.
        ->and((int) $startedAt->diffInSeconds(CarbonImmutable::now()))->toBe(150)
        ->and(($this->types)())->toBe(['start_runner', 'turn', 'kill', 'end'])
        ->and(app(AuthProxyPlaceholders::class)->resolve(($this->sent)()[0]['start']['placeholder'], '10.0.0.7'))->toBeNull()
        ->and($this->run->fresh()->account_slot_held_at)->toBeNull();
});

it('goes on after a server gave no reading for 60 seconds, twice', function () {
    $startedAt = CarbonImmutable::now();
    $silent = fn (int $second): bool => ($second >= 45 && $second < 105) || ($second >= 130 && $second < 190);
    $this->partialMock(SandboxServers::class)->shouldReceive('reading')
        ->andReturnUsing(fn (): ?HostReading => $silent((int) $startedAt->diffInSeconds(CarbonImmutable::now())) ? null : new HostReading(now()->getTimestamp(), 1, 1, 0.0, 1, 0, 1));

    $result = ($this->go)(['timeoutSeconds' => 240, 'containerName' => 'runner-1:task-5']);

    expect($result->resultSummary)->toContain('timed out after 240 seconds');
});

it('never asks for readings on the main server', function () {
    $this->partialMock(SandboxServers::class)->shouldNotReceive('reading');

    expect(($this->go)(['timeoutSeconds' => 200])->resultSummary)->toContain('timed out');
});
