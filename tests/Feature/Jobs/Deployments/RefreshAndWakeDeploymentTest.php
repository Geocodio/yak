<?php

use App\Enums\DeploymentStatus;
use App\Jobs\Deployments\RebuildDeploymentJob;
use App\Jobs\Deployments\UpdateDeploymentJob;
use App\Jobs\Deployments\WakeHibernatedDeploymentJob;
use App\Models\BranchDeployment;
use App\Services\DeploymentContainerManager;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->manager = $this->mock(DeploymentContainerManager::class);
});

function infraPush(BranchDeployment $deployment): void
{
    (new UpdateDeploymentJob($deployment->id, 'new-sha'))->handle(app(DeploymentContainerManager::class));
}

function infraWake(BranchDeployment $deployment): void
{
    (new WakeHibernatedDeploymentJob($deployment->id))->handle(app(DeploymentContainerManager::class));
}

it('refreshes the checkout of a running preview on a push', function () {
    $deployment = BranchDeployment::factory()->running()->create();
    $this->manager->shouldReceive('applyCheckoutRefresh')->once()->with(Mockery::any(), 'new-sha');

    infraPush($deployment);

    expect($deployment->logs()->where('phase', 'lifecycle')->pluck('message')->all())->toBe(['Refreshing to new-sha']);
});

it('marks a sleeping preview dirty on a push', function () {
    $deployment = BranchDeployment::factory()->hibernated()->create();
    $this->manager->shouldNotReceive('applyCheckoutRefresh');

    infraPush($deployment);

    expect($deployment->fresh())->dirty->toBeTrue()->current_commit_sha->toBe('new-sha')
        ->and($deployment->logs()->where('phase', 'lifecycle')->sole()->message)->toStartWith('Marked dirty at new-sha');
    Queue::assertNotPushed(RebuildDeploymentJob::class);
});

it('rebuilds a failed preview at the pushed commit', function () {
    $deployment = BranchDeployment::factory()->failed()->create();
    $this->manager->shouldNotReceive('applyCheckoutRefresh');

    infraPush($deployment);

    expect($deployment->fresh()->current_commit_sha)->toBe('new-sha');
    Queue::assertPushed(RebuildDeploymentJob::class, fn (RebuildDeploymentJob $job): bool => $job->deploymentId === $deployment->id);
});

it('ignores a push to a destroyed preview', function () {
    $deployment = BranchDeployment::factory()->destroyed()->create();
    $this->manager->shouldNotReceive('applyCheckoutRefresh');

    infraPush($deployment);

    expect($deployment->fresh()->current_commit_sha)->toBeNull();
    Queue::assertNothingPushed();
});

it('starts a woken preview and applies a pending push first', function (bool $isDirty, ?string $commit) {
    $deployment = BranchDeployment::factory()->create(['status' => DeploymentStatus::Starting, 'dirty' => $isDirty, 'current_commit_sha' => 'old-sha']);
    $this->manager->shouldReceive('start')->once()->with(Mockery::on(fn ($d): bool => $d->id === $deployment->id), $commit)->andReturn('10.0.0.5');

    infraWake($deployment);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Running);
})->with([
    'nothing was pushed' => [false, null],
    'a push arrived while it slept' => [true, 'old-sha'],
]);

it('records why a wake failed and throws again', function () {
    $deployment = BranchDeployment::factory()->create(['status' => DeploymentStatus::Starting]);
    $this->manager->shouldReceive('start')->andThrow(new RuntimeException('boom'));

    expect(fn () => infraWake($deployment))->toThrow(RuntimeException::class, 'boom');

    expect($deployment->fresh())->status->toBe(DeploymentStatus::Failed)->failure_reason->toBe('wake: boom');
});

it('does not wake a preview that was destroyed before a worker picked the job up', function () {
    $deployment = BranchDeployment::factory()->destroyed()->create();
    $this->manager->shouldNotReceive('start');

    infraWake($deployment);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Destroyed);
});
