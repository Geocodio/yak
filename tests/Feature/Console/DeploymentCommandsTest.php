<?php

use App\Enums\DeploymentStatus;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\SetupYakJob;
use App\Models\BranchDeployment;
use App\Models\Repository;
use App\Models\YakTask;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

function markedStatus(BranchDeployment $deployment): DeploymentStatus
{
    return BranchDeployment::withoutGlobalScopes()->findOrFail($deployment->id)->status;
}

function repositoryWithOldTemplate(string $slug, ?string $lastUsed): Repository
{
    $repository = Repository::factory()->create(['slug' => $slug, 'sandbox_base_version' => (int) config('yak.sandbox.base_version') - 1]);

    if ($lastUsed !== null) {
        YakTask::factory()->create(['repo' => $slug, 'created_at' => now()->modify($lastUsed)]);
    }

    return $repository;
}

function setupTaskCount(string $slug): int
{
    return YakTask::withoutGlobalScopes()->where('repo', $slug)->where('mode', TaskMode::Setup)->count();
}

it('marks the deployments whose container is gone as destroyed, after a dry run that changes nothing', function () {
    Process::fake(['incus list --format csv -c n' => Process::result("deploy-a\ndeploy-b\n")]);
    $gone = collect(['running', 'running', 'hibernated', 'starting', 'failed', 'pending'])
        ->map(fn (string $state) => BranchDeployment::factory()->{$state}()->create());
    $present = BranchDeployment::factory()->running()->create(['container_name' => 'deploy-a']);
    $unnamed = BranchDeployment::factory()->running()->create(['container_name' => '']);
    $destroying = BranchDeployment::factory()->create(['status' => DeploymentStatus::Destroying]);
    BranchDeployment::factory()->destroyed()->create();

    $this->artisan('yak:mark-deployments-gone', ['--dry-run' => true])
        ->expectsTable(['state', 'would mark'], [['running', 2], ['hibernated', 1], ['starting', 1], ['failed', 1], ['pending', 1]])
        ->expectsOutputToContain('Total: 6')
        ->assertSuccessful();

    $gone->each(fn (BranchDeployment $row) => expect(markedStatus($row))->toBe($row->status));

    $this->artisan('yak:mark-deployments-gone')->expectsOutputToContain('Total: 6')->assertSuccessful();

    $gone->each(fn (BranchDeployment $row) => expect(markedStatus($row))->toBe(DeploymentStatus::Destroyed));
    expect(markedStatus($present))->toBe(DeploymentStatus::Running)
        ->and(markedStatus($unnamed))->toBe(DeploymentStatus::Running)
        ->and(markedStatus($destroying))->toBe(DeploymentStatus::Destroying);

    $this->artisan('yak:mark-deployments-gone')->expectsOutputToContain('Total: 0')->assertSuccessful();
    // One listing for each of the three runs, and no other command: nothing is stopped or deleted.
    Process::assertRanTimes(fn (): bool => true, 3);
});

it('marks nothing when the container list cannot be read', function () {
    Process::fake(['incus list *' => Process::result('', "boom\n", 1)]);
    $row = BranchDeployment::factory()->running()->create();

    $this->artisan('yak:mark-deployments-gone')->expectsOutputToContain('nothing marked: boom')->assertFailed();

    expect(markedStatus($row))->toBe(DeploymentStatus::Running);
});

it('rebuilds the most recently used stale templates, up to the free setup slots', function () {
    Queue::fake();
    Process::fake();
    Repository::factory()->create(['slug' => 'acme/current']);
    repositoryWithOldTemplate('acme/recent', '-1 hour');
    repositoryWithOldTemplate('acme/older', '-5 days');
    repositoryWithOldTemplate('acme/never', null);
    repositoryWithOldTemplate('acme/inactive', '-1 minute')->update(['is_active' => false]);
    repositoryWithOldTemplate('acme/busy', '-2 days');
    YakTask::factory()->create(['repo' => 'acme/busy', 'mode' => TaskMode::Setup, 'status' => TaskStatus::Running]);

    $this->artisan('yak:rebuild-stale-templates', ['--max-running' => 3])->assertSuccessful();

    expect(array_map(setupTaskCount(...), ['acme/recent', 'acme/older', 'acme/busy', 'acme/never', 'acme/inactive', 'acme/current']))
        ->toBe([1, 1, 1, 0, 0, 0])
        ->and(Repository::where('slug', 'acme/recent')->value('sandbox_snapshot'))->toBeEmpty();
    Queue::assertPushed(SetupYakJob::class, 2);
});

it('starts no setup when the running ones fill or overfill the slots', function (int $running) {
    Queue::fake();
    Process::fake();
    repositoryWithOldTemplate('acme/recent', '-1 hour');
    YakTask::factory()->count($running)->create(['repo' => 'acme/other', 'mode' => TaskMode::Setup, 'status' => TaskStatus::Running]);

    $this->artisan('yak:rebuild-stale-templates')->assertSuccessful();

    expect(setupTaskCount('acme/recent'))->toBe(0);
    Queue::assertNotPushed(SetupYakJob::class);
})->with(['full' => 2, 'over' => 3]);

it('waits an hour after a failed setup before it rebuilds again', function () {
    Queue::fake();
    Process::fake();
    repositoryWithOldTemplate('acme/recent', '-1 hour');
    YakTask::factory()->create(['repo' => 'acme/other', 'mode' => TaskMode::Setup, 'status' => TaskStatus::Failed, 'updated_at' => now()->subMinutes(59)]);

    $this->artisan('yak:rebuild-stale-templates')->expectsOutputToContain('A setup failed in the last hour')->assertSuccessful();

    expect(setupTaskCount('acme/recent'))->toBe(0);

    $this->travel(2)->minutes();
    $this->artisan('yak:rebuild-stale-templates')->assertSuccessful();

    expect(setupTaskCount('acme/recent'))->toBe(1);
});
