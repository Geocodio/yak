<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Enums\DeploymentStatus;
use App\Jobs\Deployments\DeployBranchJob;
use App\Jobs\Deployments\RebuildDeploymentJob;
use App\Jobs\Deployments\UpdateDeploymentJob;
use App\Models\BranchDeployment;
use App\Models\Repository;
use App\Services\DeploymentContainerManager;
use App\Services\DeploymentGitHubSync;
use App\Services\DeploymentWaker;
use App\Support\PreviewHost;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Queue;
use Mockery\ExpectationInterface;

beforeEach(function () {
    Queue::fake();
    $this->manager = $this->mock(DeploymentContainerManager::class);
});

function infraBuildLogs(BranchDeployment $deployment): array
{
    return $deployment->logs()->where('phase', 'lifecycle')->orderBy('id')->get()->map(fn ($log): string => "{$log->level}: {$log->message}")->all();
}

function infraDeploy(BranchDeployment $deployment): void
{
    (new DeployBranchJob($deployment->id))->handle(app(DeploymentContainerManager::class));
}

function infraRebuild(BranchDeployment $deployment): void
{
    (new RebuildDeploymentJob($deployment->id))->handle(app(DeploymentContainerManager::class));
}

/** The branch head GitHub answers with: a sha, null for no open pull request, or a failure. */
function infraBranchHead(string|Throwable|null $head): ExpectationInterface
{
    $expectation = test()->mock(GitHubAppService::class)->shouldReceive('findOpenPullRequestForBranch')->once();

    return $head instanceof Throwable
        ? $expectation->andThrow($head)
        : $expectation->andReturn($head === null ? null : ['number' => 7, 'head' => ['sha' => $head]]);
}

it('clones the template, starts the commit and marks the deployment running', function () {
    $deployment = BranchDeployment::factory()->create(['current_commit_sha' => 'abc123']);
    $this->manager->shouldReceive('createFromTemplate')->once()->with(Mockery::on(fn ($d): bool => $d->id === $deployment->id));
    $this->manager->shouldReceive('start')->once()->with(Mockery::any(), 'abc123')->andReturn('10.0.0.10');

    infraDeploy($deployment);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Running)
        ->and(infraBuildLogs($deployment))->toBe(['info: Cloning template snapshot', 'info: Starting container', 'info: Deployment ready']);
});

it('records why a deploy failed and throws again', function () {
    $deployment = BranchDeployment::factory()->create(['current_commit_sha' => 'abc']);
    $this->manager->shouldReceive('createFromTemplate')->andThrow(new RuntimeException('clone failed'));

    expect(fn () => infraDeploy($deployment))->toThrow(RuntimeException::class, 'clone failed');

    expect($deployment->fresh())->status->toBe(DeploymentStatus::Failed)->failure_reason->toBe('deploy: clone failed')
        ->and(infraBuildLogs($deployment))->toContain('error: Deploy failed: clone failed');
});

it('deploys a destroyed preview of an open pull request again in a fresh container', function () {
    $deployment = BranchDeployment::factory()->destroyed()->create(['current_commit_sha' => 'abc123', 'failure_reason' => 'old failure', 'pr_state' => 'open']);
    $deployment->repository->update(['current_template_version' => 4, 'deployments_enabled' => true]);
    $oldContainerName = $deployment->container_name;
    $this->manager->shouldReceive('createFromTemplate')->once();
    $this->manager->shouldReceive('start')->once()->with(Mockery::any(), 'abc123')->andReturn('10.0.0.10');

    infraDeploy($deployment);

    expect($deployment->fresh())->status->toBe(DeploymentStatus::Running)
        ->container_name->not->toBe($oldContainerName)
        ->template_version->toBe(4)
        ->failure_reason->toBeNull();
});

it('waits for a running teardown before it deploys', function () {
    $deployment = BranchDeployment::factory()->create(['status' => DeploymentStatus::Destroying, 'pr_state' => 'open']);
    $deployment->repository->update(['deployments_enabled' => true]);
    $this->manager->shouldNotReceive('createFromTemplate');

    infraDeploy($deployment);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Destroying);
    Queue::assertPushed(DeployBranchJob::class, fn (DeployBranchJob $job): bool => $job->deploymentId === $deployment->id);
});

it('leaves a destroyed preview alone', function (string $prState, bool $areDeploymentsEnabled) {
    $deployment = BranchDeployment::factory()->destroyed()->create(['pr_state' => $prState]);
    $deployment->repository->update(['deployments_enabled' => $areDeploymentsEnabled]);
    $this->manager->shouldNotReceive('createFromTemplate');

    infraDeploy($deployment);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Destroyed);
    Queue::assertNothingPushed();
})->with([
    'the pull request is closed' => ['closed', true],
    'deployments are off' => ['open', false],
]);

it('rebuilds on the latest template from the head of the branch', function () {
    $repository = Repository::factory()->create(['current_template_version' => 9, 'github_full_name' => 'acme/widgets']);
    $deployment = BranchDeployment::factory()->for($repository)->running()->create(['template_version' => 3, 'current_commit_sha' => 'stalesha', 'branch_name' => 'feat/thing']);
    infraBranchHead('freshsha')->with(Mockery::any(), 'acme/widgets', 'feat/thing');
    $this->mock(DeploymentGitHubSync::class)->shouldReceive('sync');
    $this->manager->shouldReceive('destroy')->once();
    $this->manager->shouldReceive('createFromTemplate')->once()->with(Mockery::on(fn ($d): bool => $d->template_version === 9));
    $this->manager->shouldReceive('start')->once()->with(Mockery::any(), 'freshsha')->andReturn('10.0.0.5');

    infraRebuild($deployment);

    expect($deployment->fresh())->status->toBe(DeploymentStatus::Running)->template_version->toBe(9)->current_commit_sha->toBe('freshsha')
        ->and(infraBuildLogs($deployment))->toBe([
            'info: Destroying container for rebuild',
            'info: Cloning template snapshot v9',
            'info: Starting container',
            'info: Deployment ready',
        ]);
});

it('rebuilds the stored commit when GitHub gives no head', function (?Throwable $failure) {
    $deployment = BranchDeployment::factory()->running()->create(['current_commit_sha' => 'stalesha']);
    infraBranchHead($failure);
    $this->manager->shouldReceive('destroy')->once();
    $this->manager->shouldReceive('createFromTemplate')->once();
    $this->manager->shouldReceive('start')->once()->with(Mockery::any(), 'stalesha')->andReturn('10.0.0.9');

    infraRebuild($deployment);

    expect($deployment->fresh())->status->toBe(DeploymentStatus::Running)->current_commit_sha->toBe('stalesha');
})->with([
    'the branch has no open pull request' => [null],
    'GitHub cannot be reached' => [fn () => new ConnectionException('network down')],
]);

it('records a rebuild that failed while destroying the old container', function () {
    $deployment = BranchDeployment::factory()->running()->create();
    $this->manager->shouldReceive('destroy')->andThrow(new RuntimeException('destroy failed'));

    expect(fn () => infraRebuild($deployment))->toThrow(RuntimeException::class, 'destroy failed');

    expect($deployment->fresh())->status->toBe(DeploymentStatus::Failed)->failure_reason->toBe('rebuild: destroy failed');
});

it('tells GitHub each step of a rebuild that fails to clone', function () {
    $deployment = BranchDeployment::factory()->running()->create(['current_commit_sha' => 'sha']);
    infraBranchHead(null);
    $this->manager->shouldReceive('destroy')->once();
    $this->manager->shouldReceive('createFromTemplate')->once()->andThrow(new RuntimeException('boom'));
    $sync = $this->mock(DeploymentGitHubSync::class);
    foreach ([DeploymentStatus::Destroying, DeploymentStatus::Starting, DeploymentStatus::Failed] as $status) {
        $sync->shouldReceive('sync')->once()->with(Mockery::any(), $status);
    }

    expect(fn () => infraRebuild($deployment))->toThrow(RuntimeException::class, 'boom');

    expect($deployment->fresh()->failure_reason)->toBe('rebuild: boom');
});

it('gives a rebuilt preview a new hostname when an app of its recipe does not fit', function () {
    $repository = Repository::factory()->create([
        'slug' => 'example-repo',
        'preview_manifest' => ['port' => 3000, 'apps' => [['name' => 'web', 'default' => true], ['name' => 'dashboard']]],
    ]);
    $hostname = 'example-repo-' . str_repeat('x', 40) . '.yak.example.com';
    $deployment = BranchDeployment::factory()->for($repository)->running()->create(['hostname' => $hostname, 'current_commit_sha' => 'sha']);
    infraBranchHead(null);
    $this->manager->shouldReceive('destroy', 'createFromTemplate')->once();
    $this->manager->shouldReceive('start')->once()->andReturn('10.0.0.9');

    infraRebuild($deployment);

    $newHostname = $deployment->fresh()->hostname;
    expect($newHostname)->not->toBe($hostname)
        ->and(PreviewHost::appHostnameFits($newHostname, 'dashboard'))->toBeTrue();
});

it('rebuilds on the newest commit when an older push is still stored', function (?string $head, string $expected) {
    $deployment = BranchDeployment::factory()->running()->create(['current_commit_sha' => 'running-sha', 'pushed_commit_sha' => 'stored-sha']);
    infraBranchHead($head);
    $this->mock(DeploymentGitHubSync::class)->shouldReceive('sync');
    $this->manager->shouldReceive('destroy', 'createFromTemplate')->once();
    $this->manager->shouldReceive('start')->once()->with(Mockery::any(), $expected)->andReturn('10.0.0.5');

    infraRebuild($deployment);

    expect($deployment->fresh())->current_commit_sha->toBe($expected)->pushed_commit_sha->toBeNull();
    Queue::assertNotPushed(UpdateDeploymentJob::class);
})->with([
    'the branch moved on' => ['head-sha', 'head-sha'],
    'GitHub gives no head' => [null, 'stored-sha'],
]);

it('deploys a push that was stored when a stuck start was destroyed', function () {
    $deployment = BranchDeployment::factory()->destroyed()->create(['current_commit_sha' => 'stuck-sha', 'pushed_commit_sha' => 'stored-sha', 'pr_state' => 'open']);
    $deployment->repository->update(['current_template_version' => 1, 'deployments_enabled' => true]);
    $this->manager->shouldReceive('createFromTemplate')->once();
    $this->manager->shouldReceive('start')->once()->with(Mockery::any(), 'stored-sha')->andReturn('10.0.0.5');

    app(DeploymentWaker::class)->ensureReady($deployment);
    infraDeploy($deployment);

    expect($deployment->fresh())->current_commit_sha->toBe('stored-sha')->pushed_commit_sha->toBeNull();
});

it('tries a stored push again after the old container could not be deleted', function (string $pushed, int $updates) {
    $this->mock(DeploymentGitHubSync::class)->shouldReceive('sync');
    $deployment = BranchDeployment::factory()->starting()->create(['current_commit_sha' => 'claimed-sha', 'pushed_commit_sha' => $pushed]);
    $this->manager->shouldReceive('destroy')->andThrow(new RuntimeException('destroy failed'));

    expect(fn () => infraRebuild($deployment))->toThrow(RuntimeException::class, 'destroy failed');

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Failed);
    Queue::assertPushed(UpdateDeploymentJob::class, $updates);
})->with([
    'a newer commit' => ['newer-sha', 1],
    'the same commit again' => ['claimed-sha', 0],
]);
