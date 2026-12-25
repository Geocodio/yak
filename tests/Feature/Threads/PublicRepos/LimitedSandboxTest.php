<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Channels\Linear\IssueFetcher as LinearIssueFetcher;
use App\Contracts\AgentRunner;
use App\DataTransferObjects\AgentRunRequest;
use App\DataTransferObjects\AgentRunResult;
use App\Enums\DeploymentStatus;
use App\Enums\GitHubVisibility;
use App\Enums\TaskMode;
use App\Enums\ThreadKind;
use App\Events\RepositoryBecamePublic;
use App\Exceptions\SandboxCommandFailed;
use App\Jobs\Deployments\DeployBranchJob;
use App\Jobs\Deployments\DestroyDeploymentJob;
use App\Jobs\Deployments\RebuildDeploymentJob;
use App\Jobs\Deployments\WakeHibernatedDeploymentJob;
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
use App\Services\Sandboxes\SandboxServers;
use App\Services\Stacks\ChildSandboxProvisioner;
use App\Services\Threads\AuthProxyPlaceholders;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\PublicRepos\DestroyPreviewsOfPublicRepo;
use App\Services\Threads\RunnerDelivery;
use App\Services\Threads\SandboxRestorer;
use App\Services\Threads\ThreadCommands;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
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

        $manager = new IncusThreadSandboxManager(app(IncusSandboxManager::class), app(SandboxServers::class));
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
    $remove = indexOfCommand($commands, "incus file delete {$container}/home/yak/mcp-config.json");
    $removeDocker = indexOfCommand($commands, "incus file delete {$container}/home/yak/.docker/config.json");

    expect($unset)->toBeGreaterThan($copy)
        ->and($remove)->not->toBeFalse()
        ->and($removeDocker)->not->toBeFalse()
        ->and(indexOfCommand($commands, 'rm -f /home/yak'))->toBeFalse()
        ->and(indexOfCommand($commands, 'secret-value'))->toBeFalse()
        ->and(indexOfCommand($commands, 'mcp-config.json ' . $container))->toBeFalse();
    Process::assertNotRan(fn ($process) => str_contains(commandText($process), 'incus file push') && (str_contains(commandText($process), 'mcp-config.json') || str_contains(commandText($process), '.docker/config.json')));
})->with(['task', 'thread', 'preview']);

it('removes the variables and files before the container starts', function (string $kind) {
    $repository = Repository::factory()->public()->create(['slug' => 'acme/web', 'sandbox_snapshot' => 'yak-tpl-acme-web/ready']);

    if ($kind === 'task') {
        $task = YakTask::factory()->create(['repo' => $repository->slug]);
        fakeTaskSandbox("task-{$task->id}");
        app(IncusSandboxManager::class)->create($task, $repository);
        $container = "task-{$task->id}";
    } elseif ($kind === 'thread') {
        $thread = Thread::factory()->create(['repo' => $repository->slug, 'sandbox_container' => 'thread-7']);
        Process::fake(['*' => Process::result()]);
        (new IncusThreadSandboxManager(app(IncusSandboxManager::class), app(SandboxServers::class)))->start($thread);
        $container = 'thread-7';
    } else {
        $deployment = fakePreview($repository);
        $container = $deployment->container_name;
        $kind === 'preview-wake' ? app(DeploymentContainerManager::class)->start($deployment) : (function () use ($deployment): void {
            app(DeploymentContainerManager::class)->createFromTemplate($deployment);
            app(DeploymentContainerManager::class)->start($deployment);
        })();
    }

    $commands = ranProcessCommands();
    $start = indexOfCommand($commands, 'incus start');

    expect($start)->not->toBeFalse()
        ->and(indexOfCommand($commands, "incus config unset {$container} environment.YAK_TEST_SHARED_TOKEN"))->toBeLessThan($start)
        ->and(indexOfCommand($commands, "incus file delete {$container}/home/yak/mcp-config.json"))->toBeLessThan($start)
        ->and(indexOfCommand($commands, "incus file delete {$container}/home/yak/.docker/config.json"))->toBeLessThan($start);
})->with(['task', 'thread', 'preview-deploy', 'preview-wake']);

it('does not run a command in a running preview of a public repo before its access is removed', function () {
    $deployment = fakePreview(Repository::factory()->public()->create(['slug' => 'acme/web']));

    app(DeploymentContainerManager::class)->applyCheckoutRefresh($deployment, str_repeat('a', 40));

    $commands = ranProcessCommands();

    expect(indexOfCommand($commands, 'incus file delete deploy-9/home/yak/mcp-config.json'))->not->toBeFalse()
        ->and(indexOfCommand($commands, 'environment.YAK_TEST_SHARED_TOKEN'))->toBeLessThan(indexOfCommand($commands, 'git fetch'))
        ->and(indexOfCommand($commands, 'incus file delete deploy-9/home/yak/.docker/config.json'))->toBeLessThan(indexOfCommand($commands, 'git fetch'));
});

function fakePreview(Repository $repository, array $faked = []): BranchDeployment
{
    $deployment = BranchDeployment::factory()->create(['repository_id' => $repository->id, 'container_name' => 'deploy-9']);
    Process::fake([...$faked, 'incus list*' => Process::result('deploy-9,10.0.0.5 (eth0)'), '*' => Process::result(exitCode: 0)]);
    Http::fake(['*' => Http::response('ok')]);
    $resolver = Mockery::mock(PreviewManifestResolver::class);
    $resolver->shouldReceive('manifestFor')->andReturn([]);
    app()->instance(PreviewManifestResolver::class, $resolver);

    return $deployment;
}

it('does not start a limited sandbox when the removal fails', function (string $kind) {
    $repository = Repository::factory()->public()->create(['slug' => 'acme/web', 'sandbox_snapshot' => 'yak-tpl-acme-web/ready']);
    $denied = ['*file*delete*' => Process::result('', 'denied', 1)];

    if ($kind === 'task') {
        $task = YakTask::factory()->create(['repo' => $repository->slug]);
        fakeTaskSandbox("task-{$task->id}", $denied);

        expect(fn () => app(IncusSandboxManager::class)->create($task, $repository))->toThrow(SandboxCommandFailed::class, 'public repo');
    } elseif ($kind === 'thread') {
        $thread = Thread::factory()->create(['repo' => $repository->slug]);
        Process::fake([...$denied, '*' => Process::result()]);

        expect(fn () => (new IncusThreadSandboxManager(app(IncusSandboxManager::class), app(SandboxServers::class)))->start($thread))->toThrow(SandboxCommandFailed::class, 'public repo');
        Process::assertNotRan(fn ($process) => str_contains(commandText($process), 'yak-thread.env'));
    } else {
        $deployment = fakePreview($repository, $denied);

        expect(fn () => app(DeploymentContainerManager::class)->start($deployment))->toThrow(SandboxCommandFailed::class, 'public repo');
        Http::assertNothingSent();
    }

    Process::assertNotRan(fn ($process) => str_contains(commandText($process), 'incus start'));
})->with(['task', 'thread', 'preview']);

it('destroys the container it just created when the removal fails', function () {
    $repository = Repository::factory()->public()->create(['slug' => 'acme/web', 'sandbox_snapshot' => 'yak-tpl-acme-web/ready']);
    $task = YakTask::factory()->create(['repo' => $repository->slug]);
    fakeTaskSandbox("task-{$task->id}", ['*file*delete*' => Process::result('', 'denied', 1)]);

    expect(fn () => app(IncusSandboxManager::class)->create($task, $repository))->toThrow(SandboxCommandFailed::class);

    Process::assertRan(fn ($process) => commandText($process) === "incus delete task-{$task->id} --force 2>/dev/null");
});

it('destroys the new preview copy when the removal fails', function () {
    $deployment = fakePreview(Repository::factory()->public()->create(['slug' => 'acme/web']), ['*file*delete*' => Process::result('', 'denied', 1)]);

    expect(fn () => app(DeploymentContainerManager::class)->createFromTemplate($deployment))->toThrow(SandboxCommandFailed::class);

    Process::assertRan(fn ($process) => commandText($process) === 'incus delete --force deploy-9');
});

it('does not destroy an existing preview whose start fails', function () {
    $deployment = fakePreview(Repository::factory()->public()->create(['slug' => 'acme/web']), ['*file*delete*' => Process::result('', 'denied', 1)]);

    expect(fn () => app(DeploymentContainerManager::class)->start($deployment))->toThrow(SandboxCommandFailed::class);

    Process::assertNotRan(fn ($process) => str_contains(commandText($process), 'incus delete'));
});

it('does not destroy an existing thread sandbox whose start fails', function () {
    $repository = Repository::factory()->public()->create(['slug' => 'acme/web']);
    $thread = Thread::factory()->create(['repo' => $repository->slug, 'sandbox_container' => 'thread-7']);
    Process::fake(['*file*delete*' => Process::result('', 'denied', 1), '*' => Process::result()]);

    expect(fn () => (new IncusThreadSandboxManager(app(IncusSandboxManager::class), app(SandboxServers::class)))->start($thread))->toThrow(SandboxCommandFailed::class);

    Process::assertNotRan(fn ($process) => str_contains(commandText($process), 'incus delete'));
});

it('destroys the sandbox of a restore that failed to start and shows the reason', function () {
    $thread = Thread::factory()->create(['repo' => Repository::factory()->public()->create(['slug' => 'acme/web'])->slug]);
    $sandboxes = Mockery::mock(SandboxManager::class)->shouldIgnoreMissing();
    $sandboxes->shouldReceive('create')->once();
    $sandboxes->shouldReceive('start')->andThrow(new SandboxCommandFailed('Sandbox removing shared credentials for a public repo failed (exit 1): denied'));
    $sandboxes->shouldReceive('destroy')->once();
    app()->instance(SandboxManager::class, $sandboxes);

    $restored = app(SandboxRestorer::class)->restore($thread);

    expect($restored)->toBeFalse()
        ->and($thread->restoreSteps()->where('status', 'failed')->first()->error)->toContain('public repo');
});

it('destroys the copied sandbox of a sub-thread whose start fails', function () {
    $repository = Repository::factory()->public()->create(['slug' => 'acme/web']);
    $parent = Thread::factory()->create(['repo' => $repository->slug]);
    $child = Thread::factory()->child($parent)->create(['repo' => $repository->slug]);
    Process::fake();
    $sandboxes = Mockery::mock(SandboxManager::class)->shouldIgnoreMissing();
    $sandboxes->shouldReceive('copyFrom')->once();
    $sandboxes->shouldReceive('start')->andThrow(new SandboxCommandFailed('removing shared credentials failed'));
    $sandboxes->shouldReceive('destroy')->once();
    app()->instance(SandboxManager::class, $sandboxes);

    expect(fn () => app(ChildSandboxProvisioner::class)->provision($child))->toThrow(SandboxCommandFailed::class);
});

it('fails a review of a public repo with the reason when the removal fails', function () {
    $repository = Repository::factory()->public()->create(['slug' => 'acme/api', 'pr_review_enabled' => true, 'default_branch' => 'main', 'is_active' => true, 'sandbox_snapshot' => 'yak-tpl-acme-api/ready']);
    $task = YakTask::factory()->create([
        'mode' => TaskMode::Review, 'repo' => $repository->slug,
        'pr_url' => 'https://github.com/acme/api/pull/61', 'external_id' => 'https://github.com/acme/api/pull/61', 'branch_name' => 'feat/x',
        'context' => json_encode(['pr_number' => 61, 'head_sha' => 'h', 'base_sha' => 'b', 'author' => 'm', 'title' => 't', 'body' => '', 'review_scope' => 'full', 'incremental_base_sha' => null]),
    ]);
    fakeTaskSandbox("task-{$task->id}", ['*file*delete*' => Process::result('', 'denied', 1)]);
    $github = mock(GitHubAppService::class)->shouldIgnoreMissing();
    $github->shouldReceive('getInstallationToken')->andReturn('t');
    app()->instance(GitHubAppService::class, $github);

    (new RunYakReviewJob($task))->handle(app(AgentRunner::class));

    expect($task->fresh()->error_log)->toContain('public repo');
});

it('removes the previews of a repo that became public, one job each', function () {
    Queue::fake();
    $repository = Repository::factory()->public()->create(['slug' => 'acme/web']);
    $running = BranchDeployment::factory()->create(['repository_id' => $repository->id]);
    $hibernated = BranchDeployment::factory()->create(['repository_id' => $repository->id, 'status' => DeploymentStatus::Hibernated]);
    BranchDeployment::factory()->create(['repository_id' => $repository->id, 'status' => DeploymentStatus::Destroyed]);
    BranchDeployment::factory()->create(['repository_id' => Repository::factory()->create()->id]);

    app(DestroyPreviewsOfPublicRepo::class)->handle(new RepositoryBecamePublic($repository));

    Queue::assertPushed(DestroyDeploymentJob::class, 2);
    Queue::assertPushed(DestroyDeploymentJob::class, fn (DestroyDeploymentJob $job): bool => in_array($job->deploymentId, [$running->id, $hibernated->id], true));
});

it('takes a missing variable or file as already removed, with the texts Incus sends', function () {
    Process::fake([
        '*unset*' => Process::result('', "Error: Can't unset key 'environment.YAK_TEST_SHARED_TOKEN', it's not currently set", 1),
        '*file*delete*' => Process::result('', 'Error: remove /home/yak/mcp-config.json: file does not exist', 1),
        '*' => Process::result(),
    ]);

    app(IncusSandboxManager::class)->removePrivateAccess('box');

    Process::assertRan(fn ($process) => str_contains(commandText($process), 'file delete box/home/yak/.docker/config.json'));
});

it('fails when a variable or file cannot be removed for any other reason, also a missing container', function (string $pattern, string $error) {
    Process::fake([
        $pattern => Process::result('', $error, 1),
        '*' => Process::result(),
    ]);

    expect(fn () => app(IncusSandboxManager::class)->removePrivateAccess('box'))->toThrow(SandboxCommandFailed::class, 'public repo');
})->with([
    'unset denied' => ['*unset*', 'Error: permission denied'],
    'unset on a missing container' => ['*unset*', 'Error: Instance not found'],
    'delete on a missing container' => ['*file*delete*', 'Error: Instance not found'],
    'delete denied' => ['*file*delete*', 'Error: remove /home/yak/mcp-config.json: permission denied'],
]);

it('never destroys a container that another thread uses when the copy of a sub-thread cannot start', function (bool $sharesParentContainer) {
    $repository = Repository::factory()->public()->create(['slug' => 'acme/web']);
    $parent = Thread::factory()->create(['repo' => $repository->slug, 'sandbox_container' => 'yak-thread-parent']);
    $child = Thread::factory()->child($parent)->create(['repo' => $repository->slug, 'sandbox_container' => $sharesParentContainer ? 'yak-thread-parent' : 'yak-thread-own-try']);
    Process::fake();
    $sandboxes = Mockery::mock(SandboxManager::class)->shouldIgnoreMissing();
    $sandboxes->shouldReceive('copyFrom')->once();
    $sandboxes->shouldReceive('start')->andThrow(new SandboxCommandFailed('removing shared credentials failed'));
    // Its own container goes before the copy, which needs the name, and again when the copy cannot start.
    $sandboxes->shouldReceive('destroy')->times($sharesParentContainer ? 0 : 2);
    app()->instance(SandboxManager::class, $sandboxes);

    expect(fn () => app(ChildSandboxProvisioner::class)->provision($child))->toThrow(SandboxCommandFailed::class);
})->with(['shares the parent container' => [true], 'own container from an earlier try' => [false]]);

it('refuses a research sub-thread in the provisioner, so it never reaches the clean-up', function () {
    $repository = Repository::factory()->public()->create(['slug' => 'acme/web']);
    $parent = Thread::factory()->create(['repo' => $repository->slug, 'sandbox_container' => 'yak-thread-parent']);
    $research = Thread::factory()->child($parent)->create(['repo' => $repository->slug, 'kind' => ThreadKind::Research, 'sandbox_container' => 'yak-thread-parent']);

    expect(fn () => app(ChildSandboxProvisioner::class)->provision($research))->toThrow(LogicException::class);
});

it('judges the visibility of a preview by the repository as it is when the access is removed', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/web']);
    $deployment = fakePreview($repository);
    $deployment->load('repository');
    $repository->update(['github_visibility' => GitHubVisibility::Public]);

    app(DeploymentContainerManager::class)->start($deployment);

    $commands = ranProcessCommands();

    expect(indexOfCommand($commands, 'incus file delete deploy-9/home/yak/mcp-config.json'))->toBeLessThan(indexOfCommand($commands, 'incus start'));
});

it('removes its own container and stops when the preview was destroyed while the build ran', function (string $when) {
    $deployment = BranchDeployment::factory()->create(['repository_id' => Repository::factory()->public()->create(['slug' => 'acme/web'])->id, 'status' => DeploymentStatus::Pending]);
    $manager = Mockery::mock(DeploymentContainerManager::class);
    app()->instance(DeploymentContainerManager::class, $manager);
    $tearDown = fn () => BranchDeployment::query()->whereKey($deployment->id)->update(['status' => DeploymentStatus::Destroyed->value]);
    $manager->shouldReceive('createFromTemplate')->once()->andReturnUsing($when === 'before start' ? $tearDown : fn () => null);
    $manager->shouldReceive('start')->times($when === 'before start' ? 0 : 1)->andReturnUsing(function () use ($tearDown): string {
        $tearDown();

        return '10.0.0.5';
    });
    $manager->shouldReceive('destroy')->once();

    (new DeployBranchJob($deployment->id))->handle($manager);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Destroyed);
})->with(['before start', 'before running']);

it('ends without an error and keeps Destroyed when the preview is taken down and the start then fails', function (string $job) {
    $status = $job === WakeHibernatedDeploymentJob::class ? DeploymentStatus::Starting : DeploymentStatus::Pending;
    $deployment = BranchDeployment::factory()->create(['repository_id' => Repository::factory()->public()->create(['slug' => 'acme/web'])->id, 'status' => $status]);
    $manager = Mockery::mock(DeploymentContainerManager::class)->shouldIgnoreMissing();
    app()->instance(DeploymentContainerManager::class, $manager);
    $manager->shouldReceive('start')->andReturnUsing(function () use ($deployment): never {
        BranchDeployment::query()->whereKey($deployment->id)->update(['status' => DeploymentStatus::Destroyed->value]);

        throw new RuntimeException('container is gone');
    });

    (new $job($deployment->id))->handle($manager);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Destroyed)
        ->and($deployment->fresh()->failure_reason)->toBeNull();
})->with([DeployBranchJob::class, RebuildDeploymentJob::class, WakeHibernatedDeploymentJob::class]);

it('still marks a preview failed when it was not taken down', function (string $job) {
    $deployment = BranchDeployment::factory()->create(['repository_id' => Repository::factory()->create()->id, 'status' => $job === WakeHibernatedDeploymentJob::class ? DeploymentStatus::Starting : DeploymentStatus::Pending]);
    $manager = Mockery::mock(DeploymentContainerManager::class)->shouldIgnoreMissing();
    $manager->shouldReceive('start')->andThrow(new RuntimeException('boot failed'));

    expect(fn () => (new $job($deployment->id))->handle($manager))->toThrow(RuntimeException::class, 'boot failed');
    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Failed);
})->with([DeployBranchJob::class, RebuildDeploymentJob::class, WakeHibernatedDeploymentJob::class]);

it('counts a review without an answer as limited', function () {
    $task = YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => Repository::factory()->public()->create(['slug' => 'acme/api'])->slug]);
    $job = new RunYakReviewJob($task);
    $method = new ReflectionMethod($job, 'isLimited');

    expect($method->invoke($job))->toBeTrue();

    $unknown = new RunYakReviewJob(YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/gone']));

    expect($method->invoke($unknown))->toBeTrue();
});

it('pushes no MCP config to a limited thread and starts its runner without one', function () {
    $thread = Thread::factory()->create(['repo' => Repository::factory()->public()->create()->slug, 'sandbox_container' => 'thread-1', 'sandbox_state' => 'running', 'model' => 'opus']);
    Process::fake(['*' => Process::result()]);

    (new IncusThreadSandboxManager(app(IncusSandboxManager::class), app(SandboxServers::class)))->start($thread);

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

    (new IncusThreadSandboxManager(app(IncusSandboxManager::class), app(SandboxServers::class)))->start($thread);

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
