<?php

use App\Enums\DeploymentStatus;
use App\Jobs\Deployments\DestroyDeploymentJob;
use App\Jobs\Deployments\HibernateIdleDeploymentsJob;
use App\Jobs\Deployments\ReportPreviewFailureJob;
use App\Jobs\Deployments\UpdateDeploymentJob;
use App\Jobs\Deployments\WatchdogStuckDeploymentsJob;
use App\Models\BranchDeployment;
use App\Models\DeploymentLog;
use App\Models\Repository;
use App\Services\DeploymentContainerManager;
use App\Services\DeploymentGitHubSync;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    Bus::fake();
    config()->set('yak.deployments.idle_minutes', 15);
    config()->set('yak.deployments.long_lived_idle_minutes', 4320);
    config()->set('yak.deployments.stuck_starting_minutes', 30);
    config()->set('yak.deployments.stuck_destroying_minutes', 60);
});

function infraFakeIncusInfo(string $status): void
{
    Process::fake(fn () => match ($status) {
        'GONE' => Process::result(errorOutput: 'Error: Failed to fetch instance "x" in project "default": Instance not found', exitCode: 1),
        'UNCLEAR' => Process::result(errorOutput: 'Error: connection refused', exitCode: 1),
        default => Process::result("Name: x\nStatus: {$status}\n"),
    });
}

function infraStarting(int $minutes = 45): BranchDeployment
{
    return BranchDeployment::factory()->starting()->create(['updated_at' => now()->subMinutes($minutes)]);
}

function infraWatch(): void
{
    (new WatchdogStuckDeploymentsJob)->handle();
}

it('hibernates a running preview once it is idle past its limit', function (?array $longLived, int $minutesIdle, DeploymentStatus $expected) {
    $factory = BranchDeployment::factory()->running();
    $factory = $longLived === null ? $factory : $factory->longLived(...$longLived);
    $deployment = $factory->create(['last_accessed_at' => now()->subMinutes($minutesIdle)]);
    $this->mock(DeploymentContainerManager::class)->shouldReceive('stop')
        ->times($expected === DeploymentStatus::Hibernated ? 1 : 0)
        ->with(Mockery::on(fn ($d): bool => $d->id === $deployment->id));
    $this->mock(DeploymentGitHubSync::class)->shouldReceive('sync')->times($expected === DeploymentStatus::Hibernated ? 1 : 0);

    (new HibernateIdleDeploymentsJob)->handle(app(DeploymentContainerManager::class));

    expect($deployment->fresh()->status)->toBe($expected);
})->with([
    'idle past the limit' => [null, 20, DeploymentStatus::Hibernated],
    'used lately' => [null, 5, DeploymentStatus::Running],
    'long-lived within its longer limit' => [[null], 30, DeploymentStatus::Running],
    'long-lived past its own limit' => [[720], 800, DeploymentStatus::Hibernated],
    'own limit shorter than the general one' => [[5], 10, DeploymentStatus::Hibernated],
]);

it('writes nothing over a preview that moved on while its container was stopped', function (DeploymentStatus $status) {
    $deployment = BranchDeployment::factory()->running()->create(['last_accessed_at' => now()->subMinutes(20)]);
    $this->mock(DeploymentContainerManager::class)->shouldReceive('stop')->once()
        ->andReturnUsing(fn () => BranchDeployment::query()->whereKey($deployment->id)->update(['status' => $status->value]));
    $this->mock(DeploymentGitHubSync::class)->shouldNotReceive('sync');

    (new HibernateIdleDeploymentsJob)->handle(app(DeploymentContainerManager::class));

    expect($deployment->fresh()->status)->toBe($status);
})->with([
    'being destroyed' => DeploymentStatus::Destroying,
    'destroyed' => DeploymentStatus::Destroyed,
    'being rebuilt' => DeploymentStatus::Starting,
]);

it('stops only previews that run', function () {
    BranchDeployment::factory()->hibernated()->create(['last_accessed_at' => now()->subDay()]);
    BranchDeployment::factory()->failed()->create(['last_accessed_at' => now()->subDay()]);
    $this->mock(DeploymentContainerManager::class)->shouldNotReceive('stop');

    (new HibernateIdleDeploymentsJob)->handle(app(DeploymentContainerManager::class));

    expect(BranchDeployment::orderBy('id')->pluck('status')->all())->toBe([DeploymentStatus::Hibernated, DeploymentStatus::Failed]);
});

it('fails and destroys a start that hangs without a container', function () {
    infraFakeIncusInfo('GONE');
    $stuck = infraStarting();
    $young = infraStarting(10);

    infraWatch();

    expect($stuck->fresh())->status->toBe(DeploymentStatus::Failed)
        ->failure_reason->toBe('watchdog: still starting after 30 minutes and its container is gone; open the preview again or ask for a rebuild')
        ->and($young->fresh()->status)->toBe(DeploymentStatus::Starting);
    expect(Bus::dispatched(DestroyDeploymentJob::class)->pluck('deploymentId')->all())->toBe([$stuck->id]);
    Bus::assertDispatched(ReportPreviewFailureJob::class, fn ($job): bool => $job->deploymentId === $stuck->id);
});

it('says what the container of a hanging start does', function (string $status, string $sentence) {
    infraFakeIncusInfo($status);
    $stuck = infraStarting();

    infraWatch();

    expect($stuck->fresh())->status->toBe(DeploymentStatus::Failed)->failure_reason->toContain($sentence);
})->with([
    'running' => ['RUNNING', 'its container is running; the start did not finish, so the preview was removed. Opening the preview again starts a new one while its pull request is open'],
    'frozen' => ['FROZEN', 'its container is frozen; the start did not finish'],
    'error' => ['ERROR', 'its container is error; the start did not finish'],
]);

it('puts a hanging start with a stopped container to sleep, so the next visit wakes it', function () {
    infraFakeIncusInfo('STOPPED');
    $stuck = infraStarting();

    infraWatch();

    expect($stuck->fresh()->status)->toBe(DeploymentStatus::Hibernated)
        ->and(DeploymentLog::where('branch_deployment_id', $stuck->id)->sole()->message)->toStartWith('Starting stopped');
    Bus::assertNotDispatched(DestroyDeploymentJob::class);
});

it('leaves a start alone that Incus cannot tell about', function () {
    infraFakeIncusInfo('UNCLEAR');
    $stuck = infraStarting();

    infraWatch();

    expect($stuck->fresh()->status)->toBe(DeploymentStatus::Starting);
    Bus::assertNotDispatched(DestroyDeploymentJob::class);
});

it('writes nothing over a start that moved on while Incus was asked', function (string $status) {
    $stuck = infraStarting();
    Process::fake(function () use ($stuck, $status) {
        BranchDeployment::query()->where('id', $stuck->id)->update(['updated_at' => now()]);

        return Process::result("Name: x\nStatus: {$status}\n");
    });

    infraWatch();

    expect($stuck->fresh()->status)->toBe(DeploymentStatus::Starting);
    Bus::assertNotDispatched(DestroyDeploymentJob::class);
    Bus::assertNotDispatched(ReportPreviewFailureJob::class);
})->with(['STOPPED', 'RUNNING']);

it('never calls a start stuck before the container lock ran out', function () {
    config()->set('yak.deployments.stuck_starting_minutes', 5);
    infraFakeIncusInfo('STOPPED');
    $young = infraStarting(20);

    infraWatch();

    expect($young->fresh()->status)->toBe(DeploymentStatus::Starting);
});

it('checks at most ten hanging starts in one run', function () {
    infraFakeIncusInfo('RUNNING');
    BranchDeployment::factory()->for(Repository::factory())->starting()->count(12)->create(['updated_at' => now()->subMinutes(45)]);

    infraWatch();

    expect(BranchDeployment::where('status', DeploymentStatus::Failed->value)->count())->toBe(10);
    Process::assertRanTimes(fn ($process): bool => str_starts_with(implode(' ', (array) $process->command), 'incus info'), 10);
});

it('destroys again a preview that hangs in destroying', function () {
    $stuck = BranchDeployment::factory()->create(['status' => DeploymentStatus::Destroying, 'updated_at' => now()->subHours(2)]);

    infraWatch();

    expect($stuck->fresh()->status)->toBe(DeploymentStatus::Destroying);
    Bus::assertDispatched(DestroyDeploymentJob::class, fn ($job): bool => $job->deploymentId === $stuck->id);
    Bus::assertNotDispatched(ReportPreviewFailureJob::class);
});

it('ignores old running and sleeping previews', function () {
    BranchDeployment::factory()->running()->create(['updated_at' => now()->subDay()]);
    BranchDeployment::factory()->hibernated()->create(['updated_at' => now()->subDay()]);

    infraWatch();

    Bus::assertNotDispatched(DestroyDeploymentJob::class);
});

it('reports a stuck start at the commit that was starting, not at one pushed meanwhile', function () {
    infraFakeIncusInfo('GONE');
    $stuck = infraStarting();
    $startedCommit = $stuck->current_commit_sha;
    (new UpdateDeploymentJob($stuck->id, 'new-sha'))->handle(app(DeploymentContainerManager::class));

    infraWatch();

    Bus::assertDispatched(ReportPreviewFailureJob::class, fn (ReportPreviewFailureJob $job): bool => $job->commitSha === $startedCommit);
});
