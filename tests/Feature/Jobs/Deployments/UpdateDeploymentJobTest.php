<?php

use App\Jobs\Deployments\RebuildDeploymentJob;
use App\Jobs\Deployments\UpdateDeploymentJob;
use App\Models\BranchDeployment;
use App\Services\DeploymentContainerManager;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Queue;

it('applies checkout refresh when the deployment is running', function () {
    $deployment = BranchDeployment::factory()->running()->create();

    $manager = Mockery::mock(DeploymentContainerManager::class);
    $this->app->instance(DeploymentContainerManager::class, $manager);
    $manager->shouldReceive('applyCheckoutRefresh')->once()->with(Mockery::any(), 'new-sha');

    (new UpdateDeploymentJob($deployment->id, 'new-sha'))
        ->handle(app(DeploymentContainerManager::class));
});

it('marks dirty when the deployment is hibernated', function () {
    $deployment = BranchDeployment::factory()->hibernated()->create();

    $manager = Mockery::mock(DeploymentContainerManager::class);
    $this->app->instance(DeploymentContainerManager::class, $manager);
    $manager->shouldNotReceive('applyCheckoutRefresh');

    (new UpdateDeploymentJob($deployment->id, 'new-sha'))
        ->handle(app(DeploymentContainerManager::class));

    $fresh = $deployment->fresh();
    expect($fresh->dirty)->toBeTrue();
    expect($fresh->current_commit_sha)->toBe('new-sha');
});

it('rebuilds a failed deployment at the pushed commit', function () {
    Queue::fake();
    $deployment = BranchDeployment::factory()->failed()->create();

    $manager = Mockery::mock(DeploymentContainerManager::class);
    $manager->shouldNotReceive('applyCheckoutRefresh');

    (new UpdateDeploymentJob($deployment->id, 'new-sha'))->handle($manager);

    expect($deployment->fresh()->current_commit_sha)->toBe('new-sha');
    Queue::assertPushed(RebuildDeploymentJob::class, fn (RebuildDeploymentJob $job) => $job->deploymentId === $deployment->id);
});

it('is a no-op on a destroyed deployment', function () {
    $deployment = BranchDeployment::factory()->destroyed()->create();

    $manager = Mockery::mock(DeploymentContainerManager::class);
    $this->app->instance(DeploymentContainerManager::class, $manager);
    $manager->shouldNotReceive('applyCheckoutRefresh');

    (new UpdateDeploymentJob($deployment->id, 'new-sha'))
        ->handle(app(DeploymentContainerManager::class));
});

it('writes a lifecycle log when refreshing a running deployment', function () {
    $deployment = BranchDeployment::factory()->running()->create();

    $manager = Mockery::mock(DeploymentContainerManager::class);
    $this->app->instance(DeploymentContainerManager::class, $manager);
    $manager->shouldReceive('applyCheckoutRefresh')->once();

    (new UpdateDeploymentJob($deployment->id, 'new-sha'))
        ->handle(app(DeploymentContainerManager::class));

    $log = $deployment->logs()->where('phase', 'lifecycle')->latest('id')->first();
    expect($log)->not->toBeNull();
    expect($log->message)->toContain('Refreshing to new-sha');
});

it('writes a dirty-marker lifecycle log when hibernated', function () {
    $deployment = BranchDeployment::factory()->hibernated()->create();

    $manager = Mockery::mock(DeploymentContainerManager::class);
    $this->app->instance(DeploymentContainerManager::class, $manager);
    $manager->shouldNotReceive('applyCheckoutRefresh');

    (new UpdateDeploymentJob($deployment->id, 'new-sha'))
        ->handle(app(DeploymentContainerManager::class));

    $log = $deployment->logs()->where('phase', 'lifecycle')->latest('id')->first();
    expect($log->message)->toContain('Marked dirty');
});

it('serializes refreshes of the same deployment', function () {
    $middleware = (new UpdateDeploymentJob(7, 'sha'))->middleware();

    expect($middleware)->toHaveCount(1)
        ->and($middleware[0])->toBeInstanceOf(WithoutOverlapping::class)
        ->and($middleware[0]->key)->toBe('deployment-refresh:7')
        ->and((new UpdateDeploymentJob(8, 'sha'))->middleware()[0]->key)->toBe('deployment-refresh:8');
});
