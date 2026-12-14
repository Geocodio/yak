<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Channels\Linear\IssueFetcher as LinearIssueFetcher;
use App\Contracts\AgentRunner;
use App\DataTransferObjects\AgentRunRequest;
use App\DataTransferObjects\AgentRunResult;
use App\Enums\TaskMode;
use App\Jobs\RunYakReviewJob;
use App\Models\BranchDeployment;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\LinearOauthConnection;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use App\Services\DeploymentContainerManager;
use App\Services\IncusSandboxManager;
use App\Services\PreviewManifestResolver;
use App\Services\Threads\AuthProxyPlaceholders;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\RunnerDelivery;
use App\Services\Threads\ThreadCommands;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

beforeEach(function () {
    Sleep::fake();
    putenv('YAK_TEST_SHARED_TOKEN=secret-value');
    config()->set('yak.agent_passthrough_env', 'YAK_TEST_SHARED_TOKEN');
    $this->mcpFile = tempnam(sys_get_temp_dir(), 'mcp');
    file_put_contents($this->mcpFile, '{"mcpServers":{"acme":{"command":"x"}}}');
    config()->set('yak.mcp_config_path', $this->mcpFile);
    $this->dockerFile = tempnam(sys_get_temp_dir(), 'docker');
    file_put_contents($this->dockerFile, '{"auths":{}}');
    config()->set('yak.sandbox.docker_config_source', $this->dockerFile);
});

afterEach(function () {
    putenv('YAK_TEST_SHARED_TOKEN');
    @unlink($this->mcpFile);
    @unlink($this->dockerFile);
});

function commandText(object $process): string
{
    return is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;
}

function indexOfCommand(array $commands, string $needle): int|false
{
    foreach ($commands as $index => $command) {
        if (str_contains($command, $needle)) {
            return $index;
        }
    }

    return false;
}

function fakeTaskSandbox(string $container, array $overrides = []): void
{
    Process::fake([
        ...$overrides,
        "incus info *{$container}*" => Process::result(exitCode: 1),
        'incus snapshot list *' => Process::result(output: 'ready,', exitCode: 0),
        "incus exec {$container} -- systemctl is-system-running 2>/dev/null" => Process::result(output: 'running', exitCode: 0),
        '*' => Process::result(exitCode: 0),
    ]);
}

it('takes the variables, MCP config and registry login out of a limited sandbox', function (string $kind) {
    $repository = Repository::factory()->public()->create(['slug' => 'acme/web', 'sandbox_snapshot' => 'yak-tpl-acme-web/ready']);

    if ($kind === 'task') {
        $task = YakTask::factory()->create(['repo' => $repository->slug]);
        $container = "task-{$task->id}";
        fakeTaskSandbox($container);

        app(IncusSandboxManager::class)->create($task, $repository);
    } elseif ($kind === 'thread') {
        $thread = Thread::factory()->create(['repo' => $repository->slug]);
        $container = "yak-thread-{$thread->id}";
        Process::fake(['*' => Process::result()]);

        $manager = new IncusThreadSandboxManager(app(IncusSandboxManager::class));
        $manager->create($thread);
        $manager->start($thread);
    } else {
        $deployment = BranchDeployment::factory()->create(['repository_id' => $repository->id, 'container_name' => 'deploy-9']);
        $container = 'deploy-9';
        Process::fake(['incus list*' => Process::result('deploy-9,10.0.0.5 (eth0)'), '*' => Process::result(exitCode: 0)]);
        Http::fake(['*' => Http::response('ok')]);
        $resolver = Mockery::mock(PreviewManifestResolver::class);
        $resolver->shouldReceive('manifestFor')->andReturn([]);
        app()->instance(PreviewManifestResolver::class, $resolver);
        $manager = app(DeploymentContainerManager::class);

        $manager->createFromTemplate($deployment);
        $manager->start($deployment);
    }

    $commands = ranProcessCommands();
    $copy = indexOfCommand($commands, 'incus copy');
    $unset = indexOfCommand($commands, "incus config unset {$container} environment.YAK_TEST_SHARED_TOKEN");
    $remove = indexOfCommand($commands, 'rm -f /home/yak/mcp-config.json /home/yak/.docker/config.json');

    expect($unset)->toBeGreaterThan($copy)
        ->and($remove)->not->toBeFalse()
        ->and(indexOfCommand($commands, 'secret-value'))->toBeFalse()
        ->and(indexOfCommand($commands, 'mcp-config.json ' . $container))->toBeFalse();
    Process::assertNotRan(fn ($process) => str_contains(commandText($process), 'incus file push') && (str_contains(commandText($process), 'mcp-config.json') || str_contains(commandText($process), '.docker/config.json')));
})->with(['task', 'thread', 'preview']);

it('removes the access before the agent can run in a task sandbox', function () {
    $repository = Repository::factory()->public()->create(['slug' => 'acme/web', 'sandbox_snapshot' => 'yak-tpl-acme-web/ready']);
    $task = YakTask::factory()->create(['repo' => $repository->slug]);
    fakeTaskSandbox("task-{$task->id}");

    app(IncusSandboxManager::class)->create($task, $repository);

    $commands = ranProcessCommands();

    expect(indexOfCommand($commands, 'incus config unset'))->toBeLessThan(indexOfCommand($commands, 'incus start'))
        ->and(indexOfCommand($commands, 'rm -f /home/yak/mcp-config.json'))->toBeGreaterThan(indexOfCommand($commands, 'incus start'));
});

it('does not start a limited sandbox when the removal fails', function (string $kind) {
    $repository = Repository::factory()->public()->create(['slug' => 'acme/web', 'sandbox_snapshot' => 'yak-tpl-acme-web/ready']);

    if ($kind === 'task') {
        $task = YakTask::factory()->create(['repo' => $repository->slug]);
        fakeTaskSandbox("task-{$task->id}", ['*rm -f /home/yak/mcp-config.json*' => Process::result('', 'denied', 1)]);

        expect(fn () => app(IncusSandboxManager::class)->create($task, $repository))->toThrow(RuntimeException::class);
    } elseif ($kind === 'thread') {
        $thread = Thread::factory()->create(['repo' => $repository->slug]);
        Process::fake(['*rm -f /home/yak/mcp-config.json*' => Process::result('', 'denied', 1), '*' => Process::result()]);

        expect(fn () => (new IncusThreadSandboxManager(app(IncusSandboxManager::class)))->start($thread))->toThrow(RuntimeException::class);
        Process::assertNotRan(fn ($process) => str_contains(commandText($process), 'yak-thread.env'));
    } else {
        $deployment = BranchDeployment::factory()->create(['repository_id' => $repository->id, 'container_name' => 'deploy-9']);
        Process::fake(['*rm -f /home/yak/mcp-config.json*' => Process::result('', 'denied', 1), '*' => Process::result()]);
        $resolver = Mockery::mock(PreviewManifestResolver::class);
        $resolver->shouldReceive('manifestFor')->andReturn([]);
        app()->instance(PreviewManifestResolver::class, $resolver);
        Http::fake();

        expect(fn () => app(DeploymentContainerManager::class)->start($deployment))->toThrow(RuntimeException::class);
        Http::assertNothingSent();
    }
})->with(['task', 'thread', 'preview']);

it('fails when an environment variable cannot be unset for another reason than not being set', function () {
    Process::fake([
        '*unset*' => Process::result('', 'Error: permission denied', 1),
        '*' => Process::result(),
    ]);

    expect(fn () => app(IncusSandboxManager::class)->removePrivateAccess('box'))->toThrow(RuntimeException::class);

    Process::fake([
        '*unset*' => Process::result('', 'Error: Property not set', 1),
        '*' => Process::result(),
    ]);

    app(IncusSandboxManager::class)->removePrivateAccess('box');
});

it('pushes no MCP config to a limited thread and starts its runner without one', function () {
    $thread = Thread::factory()->create(['repo' => Repository::factory()->public()->create()->slug, 'sandbox_container' => 'thread-1', 'sandbox_state' => 'running', 'model' => 'opus']);
    Process::fake(['*' => Process::result()]);

    (new IncusThreadSandboxManager(app(IncusSandboxManager::class)))->start($thread);

    Process::assertNotRan(fn ($process) => str_contains(commandText($process), 'mcp-config.json') && str_contains(commandText($process), 'file push'));

    app(SandboxManager::class)->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));
    $placeholders = Mockery::mock(AuthProxyPlaceholders::class);
    $placeholders->shouldReceive('issue')->andReturn('yakph');
    $connection = Connection::factory()->create(['tools' => [['name' => 'read_report', 'description' => 'Reads.', 'inputSchema' => ['type' => 'object']]]]);

    (new ThreadCommands(app(BrokerStreams::class), app(SandboxManager::class), $placeholders, app(ClaudeModelCatalog::class), app(RunnerDelivery::class)))
        ->startRunner($thread, ClaudeAccount::factory()->create(), null, 'x');

    $start = app(BrokerStreams::class)->commands('threads:' . $thread->id)[0]['start'];

    expect($start['mcpConfigPath'])->toBeNull()
        ->and($start['connections'])->toBe([])
        ->and($connection->slug)->not->toBeEmpty();
});

it('leaves the sandbox of a private repo as it is', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/web', 'sandbox_snapshot' => 'yak-tpl-acme-web/ready']);
    $task = YakTask::factory()->create(['repo' => $repository->slug]);
    fakeTaskSandbox("task-{$task->id}");

    app(IncusSandboxManager::class)->create($task, $repository);

    Process::assertRan(fn ($process) => str_contains(commandText($process), 'incus config set') && str_contains(commandText($process), 'environment.YAK_TEST_SHARED_TOKEN'));
    Process::assertRan(fn ($process) => str_contains(commandText($process), 'incus file push') && str_contains(commandText($process), 'mcp-config.json'));
    Process::assertRan(fn ($process) => str_contains(commandText($process), 'incus file push') && str_contains(commandText($process), '.docker/config.json'));
    Process::assertNotRan(fn ($process) => str_contains(commandText($process), 'incus config unset'));

    $thread = Thread::factory()->create(['repo' => $repository->slug, 'sandbox_container' => 'thread-2', 'sandbox_state' => 'running']);
    Process::fake(['*' => Process::result()]);

    (new IncusThreadSandboxManager(app(IncusSandboxManager::class)))->start($thread);

    Process::assertRan(fn ($process) => str_contains(commandText($process), 'mcp-config.json'));
    Process::assertNotRan(fn ($process) => str_contains(commandText($process), 'incus config unset'));
});

it('does not fetch the Linear issue for a review in a public repo and starts the agent without MCP config', function () {
    LinearOauthConnection::factory()->create();
    $repository = Repository::factory()->public()->create(['slug' => 'acme/api', 'pr_review_enabled' => true, 'default_branch' => 'main', 'is_active' => true]);
    $task = YakTask::factory()->create([
        'mode' => TaskMode::Review, 'repo' => $repository->slug,
        'pr_url' => 'https://github.com/acme/api/pull/61', 'external_id' => 'https://github.com/acme/api/pull/61', 'branch_name' => 'feat/x',
        'context' => json_encode(['pr_number' => 61, 'head_sha' => 'h', 'base_sha' => 'b', 'author' => 'm', 'title' => 't', 'body' => 'Fixes ACME-99', 'review_scope' => 'full', 'incremental_base_sha' => null]),
    ]);

    $sandbox = mock(IncusSandboxManager::class)->shouldIgnoreMissing();
    $sandbox->shouldReceive('create')->andReturn('c');
    $sandbox->shouldReceive('run')->andReturn(Process::result(output: '', exitCode: 0));
    $sandbox->shouldReceive('destroy');
    app()->instance(IncusSandboxManager::class, $sandbox);

    $fetcher = mock(LinearIssueFetcher::class);
    $fetcher->shouldNotReceive('fetch');
    app()->instance(LinearIssueFetcher::class, $fetcher);

    fakeReviewParser();

    $requests = [];
    $agent = mock(AgentRunner::class);
    $agent->shouldReceive('run')->andReturnUsing(function (AgentRunRequest $request) use (&$requests): AgentRunResult {
        $requests[] = $request;

        return new AgentRunResult(sessionId: 's', resultSummary: 'prose review', costUsd: 0, numTurns: 1, durationMs: 1, isError: false, rawOutput: '');
    });
    app()->instance(AgentRunner::class, $agent);

    $github = mock(GitHubAppService::class);
    $github->shouldReceive('getInstallationToken')->andReturn('t');
    $github->shouldReceive('listPullRequestFilesOrFail')->andReturn([['filename' => 'app/Foo.php', 'patch' => "@@ -10,5 +10,10 @@\n context\n+added"]]);
    $github->shouldReceive('createPullRequestReview')->andReturn(['id' => 1, 'comments' => []]);
    app()->instance(GitHubAppService::class, $github);

    (new RunYakReviewJob($task))->handle(app(AgentRunner::class));

    expect($requests)->not->toBeEmpty()
        ->and($requests[0]->mcpConfigPath)->toBeNull();
});
