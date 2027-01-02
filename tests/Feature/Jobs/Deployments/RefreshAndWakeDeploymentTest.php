<?php

use App\Enums\DeploymentStatus;
use App\Jobs\Deployments\DeployBranchJob;
use App\Jobs\Deployments\RebuildDeploymentJob;
use App\Jobs\Deployments\ReportPreviewFailureJob;
use App\Jobs\Deployments\UpdateDeploymentJob;
use App\Jobs\Deployments\WakeHibernatedDeploymentJob;
use App\Models\BranchDeployment;
use App\Services\DeploymentContainerManager;
use App\Services\DeploymentGitHubSync;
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

it('rebuilds a failed preview once when a push arrives as two webhooks', function () {
    $deployment = BranchDeployment::factory()->failed()->create();

    infraPush($deployment);
    infraPush($deployment);

    expect($deployment->fresh())->status->toBe(DeploymentStatus::Starting)->current_commit_sha->toBe('new-sha');
    Queue::assertPushed(RebuildDeploymentJob::class, 1);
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

it('remembers a push to a preview that has not finished starting', function (DeploymentStatus $status) {
    $deployment = BranchDeployment::factory()->create(['status' => $status, 'current_commit_sha' => 'old-sha', 'updated_at' => now()->subMinutes(5)]);
    $this->manager->shouldNotReceive('applyCheckoutRefresh');

    infraPush($deployment);

    // The watchdog measures a stuck start by updated_at, so a push must not move it.
    expect($deployment->fresh())->status->toBe($status)->dirty->toBeFalse()->current_commit_sha->toBe('old-sha')->pushed_commit_sha->toBe('new-sha')
        ->updated_at->equalTo($deployment->updated_at)->toBeTrue()
        ->and($deployment->logs()->where('phase', 'lifecycle')->sole()->message)->toStartWith('Saved new-sha');
})->with([DeploymentStatus::Pending, DeploymentStatus::Starting]);

it('deploys the commit that was pushed before the deploy ran', function () {
    $deployment = BranchDeployment::factory()->create(['current_commit_sha' => 'old-sha']);
    $this->manager->shouldReceive('createFromTemplate')->once();
    $this->manager->shouldReceive('start')->once()->with(Mockery::any(), 'new-sha')->andReturn('10.0.0.5');

    infraPush($deployment);
    (new DeployBranchJob($deployment->id))->handle(app(DeploymentContainerManager::class));

    expect($deployment->fresh())->status->toBe(DeploymentStatus::Running)->current_commit_sha->toBe('new-sha');
    Queue::assertNotPushed(UpdateDeploymentJob::class);
});

it('applies a push that arrived during a start once the start ends', function (string $jobClass, DeploymentStatus $before, bool $fails) {
    $this->mock(DeploymentGitHubSync::class)->shouldReceive('sync');
    $deployment = BranchDeployment::factory()->create(['status' => $before, 'current_commit_sha' => 'old-sha']);
    $this->manager->shouldReceive('destroy', 'createFromTemplate');
    $this->manager->shouldReceive('start')->once()->andReturnUsing(function () use ($deployment, $fails): string {
        infraPush($deployment);

        return $fails ? throw new RuntimeException('boom') : '10.0.0.5';
    });

    $run = fn () => (new $jobClass($deployment->id))->handle(app(DeploymentContainerManager::class));
    $fails ? expect($run)->toThrow(RuntimeException::class, 'boom') : $run();

    expect($deployment->fresh())->status->toBe($fails ? DeploymentStatus::Failed : DeploymentStatus::Running)
        ->current_commit_sha->toBe('old-sha')
        ->pushed_commit_sha->toBe('new-sha')
        ->dirty->toBeFalse();
    Queue::assertPushed(UpdateDeploymentJob::class, 1);
    Queue::assertPushed(UpdateDeploymentJob::class, fn (UpdateDeploymentJob $job): bool => $job->deploymentId === $deployment->id && $job->appliesStoredCommit);
    Queue::assertPushed(ReportPreviewFailureJob::class, $fails ? 1 : 0);

    if ($fails) {
        Queue::assertPushed(ReportPreviewFailureJob::class, fn (ReportPreviewFailureJob $job): bool => $job->commitSha === 'old-sha');
    }
})->with([
    'deploy' => [DeployBranchJob::class, DeploymentStatus::Pending],
    'rebuild' => [RebuildDeploymentJob::class, DeploymentStatus::Running],
    'wake' => [WakeHibernatedDeploymentJob::class, DeploymentStatus::Starting],
])->with(['the start succeeds' => false, 'the start fails' => true]);

it('has nothing left to apply when the commit that is starting is pushed again', function () {
    $deployment = BranchDeployment::factory()->create(['status' => DeploymentStatus::Starting, 'current_commit_sha' => 'new-sha']);
    $this->manager->shouldReceive('start')->once()->andReturnUsing(function () use ($deployment): string {
        infraPush($deployment);

        return '10.0.0.5';
    });

    infraWake($deployment);

    expect($deployment->fresh())->status->toBe(DeploymentStatus::Running)->dirty->toBeFalse()->pushed_commit_sha->toBeNull();
    Queue::assertNotPushed(UpdateDeploymentJob::class);
});

it('applies the stored commit of a running preview', function () {
    $deployment = BranchDeployment::factory()->running()->create(['pushed_commit_sha' => 'stored-sha']);
    $this->manager->shouldReceive('applyCheckoutRefresh')->once()->with(Mockery::any(), 'stored-sha');

    UpdateDeploymentJob::forStoredCommit($deployment->id, 'stored-sha')->handle($this->manager);

    expect($deployment->fresh()->pushed_commit_sha)->toBeNull();
});

it('does not go back to the stored commit after a newer push was applied first', function () {
    $deployment = BranchDeployment::factory()->running()->create(['pushed_commit_sha' => 'stored-sha']);
    $this->manager->shouldReceive('applyCheckoutRefresh')->once()->with(Mockery::any(), 'new-sha');

    infraPush($deployment);
    UpdateDeploymentJob::forStoredCommit($deployment->id, 'stored-sha')->handle($this->manager);
});

it('reads a job that an earlier release queued as a push', function () {
    $payload = str_replace('s:19:"appliesStoredCommit";b:0;', '', serialize(new UpdateDeploymentJob(1, 'new-sha')), $removed);
    $job = unserialize((string) preg_replace_callback('/^(O:\d+:"[^"]+":)(\d+)/', fn (array $match): string => $match[1] . ($match[2] - $removed), $payload));

    expect($job)->appliesStoredCommit->toBeFalse()->commitSha->toBe('new-sha');
});

it('does not go back to the stored commit after the refresh to a newer push failed', function () {
    $deployment = BranchDeployment::factory()->running()->create(['pushed_commit_sha' => 'stored-sha']);
    $this->manager->shouldReceive('applyCheckoutRefresh')->twice()->with(Mockery::any(), 'new-sha')->andReturnUsing(function (): void {
        static $attempts = 0;

        if (++$attempts === 1) {
            throw new RuntimeException('boom');
        }
    });

    expect(fn () => infraPush($deployment))->toThrow(RuntimeException::class, 'boom');
    expect($deployment->fresh()->pushed_commit_sha)->toBe('new-sha');

    UpdateDeploymentJob::forStoredCommit($deployment->id, 'stored-sha')->handle($this->manager);

    expect($deployment->fresh()->pushed_commit_sha)->toBeNull();
});
