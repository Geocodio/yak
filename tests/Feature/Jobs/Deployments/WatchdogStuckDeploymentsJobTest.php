<?php

use App\Enums\DeploymentStatus;
use App\Jobs\Deployments\DestroyDeploymentJob;
use App\Jobs\Deployments\ReportPreviewFailureJob;
use App\Jobs\Deployments\WatchdogStuckDeploymentsJob;
use App\Models\BranchDeployment;
use App\Models\DeploymentLog;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Process;

function fakeIncusInfo(string $status): void
{
    Process::fake(fn () => match ($status) {
        'GONE' => Process::result(errorOutput: 'Error: Failed to fetch instance "x" in project "default": Instance not found', exitCode: 1),
        'UNCLEAR' => Process::result(errorOutput: 'Error: connection refused', exitCode: 1),
        default => Process::result("Name: x\nStatus: {$status}\n"),
    });
}

beforeEach(function () {
    Bus::fake();
    fakeIncusInfo('GONE');
    config()->set('yak.deployments.stuck_starting_minutes', 30);
    config()->set('yak.deployments.stuck_destroying_minutes', 60);
});

it('destroys deployments stuck in starting past the threshold', function () {
    $stuck = BranchDeployment::factory()->starting()->create();
    BranchDeployment::query()->where('id', $stuck->id)->update(['updated_at' => now()->subMinutes(45)]);

    $fresh = BranchDeployment::factory()->starting()->create();
    BranchDeployment::query()->where('id', $fresh->id)->update(['updated_at' => now()->subMinutes(10)]);

    (new WatchdogStuckDeploymentsJob)->handle();

    Bus::assertDispatched(DestroyDeploymentJob::class, fn ($job) => $job->deploymentId === $stuck->id);
    Bus::assertNotDispatched(DestroyDeploymentJob::class, fn ($job) => $job->deploymentId === $fresh->id);
});

it('redestroys deployments stuck in destroying past the threshold', function () {
    $stuck = BranchDeployment::factory()->hibernated()->create();
    BranchDeployment::query()->where('id', $stuck->id)->update([
        'status' => 'destroying',
        'updated_at' => now()->subHours(2),
    ]);

    (new WatchdogStuckDeploymentsJob)->handle();

    Bus::assertDispatched(DestroyDeploymentJob::class, fn ($job) => $job->deploymentId === $stuck->id);
});

it('ignores running and hibernated deployments', function () {
    $running = BranchDeployment::factory()->running()->create();
    BranchDeployment::query()->where('id', $running->id)->update(['updated_at' => now()->subDays(1)]);

    $hibernated = BranchDeployment::factory()->hibernated()->create();
    BranchDeployment::query()->where('id', $hibernated->id)->update(['updated_at' => now()->subDays(1)]);

    (new WatchdogStuckDeploymentsJob)->handle();

    Bus::assertNotDispatched(DestroyDeploymentJob::class);
});

it('marks a deployment stuck in starting as failed so preview repair hears about it', function () {
    $stuck = BranchDeployment::factory()->starting()->create();
    BranchDeployment::query()->where('id', $stuck->id)->update(['updated_at' => now()->subMinutes(45)]);

    (new WatchdogStuckDeploymentsJob)->handle();

    expect($stuck->fresh())
        ->status->toBe(DeploymentStatus::Failed)
        ->failure_reason->toBe('watchdog: still starting after 30 minutes and its container is gone; open the preview again or ask for a rebuild');
    Bus::assertDispatched(ReportPreviewFailureJob::class, fn ($job) => $job->deploymentId === $stuck->id);
});

it('leaves a deployment stuck in destroying in its state', function () {
    $stuck = BranchDeployment::factory()->hibernated()->create();
    BranchDeployment::query()->where('id', $stuck->id)->update([
        'status' => 'destroying',
        'updated_at' => now()->subHours(2),
    ]);

    (new WatchdogStuckDeploymentsJob)->handle();

    expect($stuck->fresh()->status)->toBe(DeploymentStatus::Destroying);
    Bus::assertNotDispatched(ReportPreviewFailureJob::class);
});

it('puts a stuck start whose container is stopped back to hibernated, so the next visit wakes it', function () {
    fakeIncusInfo('STOPPED');
    $stuck = BranchDeployment::factory()->starting()->create();
    BranchDeployment::query()->where('id', $stuck->id)->update(['updated_at' => now()->subMinutes(45)]);

    (new WatchdogStuckDeploymentsJob)->handle();

    expect($stuck->fresh()->status)->toBe(DeploymentStatus::Hibernated)
        ->and(DeploymentLog::where('branch_deployment_id', $stuck->id)->where('message', 'like', '%Starting stopped%')->exists())->toBeTrue();
    Bus::assertNotDispatched(DestroyDeploymentJob::class);
});

it('fails a stuck start whose container is not stopped, with a sentence for a person', function (string $status, string $sentence) {
    fakeIncusInfo($status);
    $stuck = BranchDeployment::factory()->starting()->create();
    BranchDeployment::query()->where('id', $stuck->id)->update(['updated_at' => now()->subMinutes(45)]);

    (new WatchdogStuckDeploymentsJob)->handle();

    expect($stuck->fresh()->status)->toBe(DeploymentStatus::Failed)
        ->and($stuck->fresh()->failure_reason)->toContain($sentence);
})->with([
    'running' => ['RUNNING', 'its container is running; the start did not finish, so the preview was removed. Opening the preview again starts a new one while its pull request is open'],
    'frozen' => ['FROZEN', 'its container is frozen; the start did not finish'],
    'error' => ['ERROR', 'its container is error; the start did not finish'],
]);

it('writes nothing over a start that moved on while Incus was asked', function (string $status) {
    $stuck = BranchDeployment::factory()->starting()->create();
    BranchDeployment::query()->where('id', $stuck->id)->update(['updated_at' => now()->subMinutes(45)]);
    Process::fake(function () use ($stuck, $status) {
        BranchDeployment::query()->where('id', $stuck->id)->update(['updated_at' => now()]);

        return Process::result("Name: x\nStatus: {$status}\n");
    });

    (new WatchdogStuckDeploymentsJob)->handle();

    expect($stuck->fresh()->status)->toBe(DeploymentStatus::Starting);
    Bus::assertNotDispatched(DestroyDeploymentJob::class);
    Bus::assertNotDispatched(ReportPreviewFailureJob::class);
})->with(['STOPPED', 'RUNNING']);

it('checks at most ten stuck starts in one run', function () {
    fakeIncusInfo('RUNNING');
    $stuck = BranchDeployment::factory()->starting()->count(12)->create();
    BranchDeployment::query()->whereIn('id', $stuck->pluck('id'))->update(['updated_at' => now()->subMinutes(45)]);

    (new WatchdogStuckDeploymentsJob)->handle();

    expect(BranchDeployment::where('status', DeploymentStatus::Failed->value)->count())->toBe(10);
    Process::assertRanTimes(fn ($process) => str_starts_with(implode(' ', (array) $process->command), 'incus info'), 10);
});

it('leaves a stuck start alone when Incus gives an unclear answer', function () {
    fakeIncusInfo('UNCLEAR');
    $stuck = BranchDeployment::factory()->starting()->create();
    BranchDeployment::query()->where('id', $stuck->id)->update(['updated_at' => now()->subMinutes(45)]);

    (new WatchdogStuckDeploymentsJob)->handle();

    expect($stuck->fresh()->status)->toBe(DeploymentStatus::Starting);
    Bus::assertNotDispatched(DestroyDeploymentJob::class);
});

it('waits longer than the lifetime of the container lock before it calls a start stuck', function () {
    config()->set('yak.deployments.stuck_starting_minutes', 5);
    fakeIncusInfo('STOPPED');
    $young = BranchDeployment::factory()->starting()->create();
    BranchDeployment::query()->where('id', $young->id)->update(['updated_at' => now()->subMinutes(20)]);

    (new WatchdogStuckDeploymentsJob)->handle();

    expect($young->fresh()->status)->toBe(DeploymentStatus::Starting);
});
