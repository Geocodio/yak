<?php

use App\Channels\GitHub\AppService;
use App\Enums\DeploymentStatus;
use App\Jobs\Deployments\DestroyDeploymentJob;
use App\Jobs\Deployments\GarbageCollectTemplateSnapshotsJob;
use App\Jobs\Deployments\SweepExpiredDeploymentsJob;
use App\Models\BranchDeployment;
use App\Models\Repository;
use App\Services\DeploymentContainerManager;
use App\Services\DeploymentGitHubSync;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Process;

function infraDestroy(BranchDeployment $deployment): void
{
    (new DestroyDeploymentJob($deployment->id))->handle(app(DeploymentContainerManager::class), app(DeploymentGitHubSync::class));
}

/**
 * Runs the collection over the snapshots Incus lists and returns those it deleted, as "template/snapshot" however the
 * command spells them.
 *
 * @return list<string>
 */
function infraCollectSnapshots(string ...$listed): array
{
    $deleted = [];
    Process::fake(function ($process) use ($listed, &$deleted) {
        if (preg_match('#snapshot delete (\S+?)[ /](ready-v\d+)#', $process->command, $match) === 1) {
            $deleted[] = "{$match[1]}/{$match[2]}";
        }

        return Process::result(str_contains($process->command, 'snapshot list') ? implode("\n", $listed) : '');
    });

    (new GarbageCollectTemplateSnapshotsJob)->handle();

    return $deleted;
}

it('destroys the container of a preview, even one that is still starting', function (string $state) {
    $deployment = BranchDeployment::factory()->{$state}()->create();
    $this->mock(DeploymentContainerManager::class)->shouldReceive('destroy')->once();

    infraDestroy($deployment);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Destroyed);
})->with(['running', 'starting']);

it('does nothing for a destroyed preview', function () {
    $deployment = BranchDeployment::factory()->destroyed()->create();
    $this->mock(DeploymentContainerManager::class)->shouldNotReceive('destroy');

    infraDestroy($deployment);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Destroyed);
});

it('retires the GitHub deployment of a destroyed preview', function () {
    config()->set('yak.channels.github.installation_id', 42);
    $deployment = BranchDeployment::factory()->failed('boom')->create(['github_deployment_id' => 987]);
    $this->mock(DeploymentContainerManager::class)->shouldReceive('destroy')->once();
    $github = $this->mock(AppService::class);
    $github->shouldReceive('createDeploymentStatus')->once()->with(42, Mockery::any(), 987, 'inactive', Mockery::any(), Mockery::any(), Mockery::any());
    $github->shouldReceive('deleteDeployment')->once()->with(42, Mockery::any(), 987);

    infraDestroy($deployment);

    expect($deployment->fresh()->github_deployment_id)->toBeNull();
});

it('deletes the template snapshots that no repository and no preview uses', function () {
    $repository = Repository::factory()->create(['slug' => 'example-repo', 'current_template_version' => 4]);
    BranchDeployment::factory()->for($repository)->running()->create(['template_version' => 2]);
    Repository::factory()->create(['slug' => 'acme/new-name', 'current_template_version' => 0, 'sandbox_snapshot' => 'yak-tpl-acme-old-name/ready-v3']);

    $deleted = infraCollectSnapshots(
        'yak-tpl-example-repo/ready-v1',
        'yak-tpl-example-repo/ready-v2',
        'yak-tpl-example-repo/ready-v3',
        'yak-tpl-example-repo/ready-v4',
        'yak-tpl-acme-old-name/ready-v3',
    );

    expect($deleted)->toBe(['yak-tpl-example-repo/ready-v1', 'yak-tpl-example-repo/ready-v3']);
});

it('keeps the current template of a repository without previews', function () {
    Repository::factory()->create(['slug' => 'foo', 'current_template_version' => 5, 'sandbox_snapshot' => null]);

    expect(infraCollectSnapshots('yak-tpl-foo/ready-v4', 'yak-tpl-foo/ready-v5'))->toBe(['yak-tpl-foo/ready-v4']);
});

it('destroys previews that nobody opened for the set number of days', function () {
    Bus::fake();
    config()->set('yak.deployments.destroy_days', 30);
    $repository = Repository::factory()->create();
    $make = fn (string $state, array $attributes) => BranchDeployment::factory()->for($repository)->{$state}()->create($attributes);
    $stale = $make('hibernated', ['last_accessed_at' => now()->subDays(31)]);
    $neverOpened = $make('failed', ['last_accessed_at' => null, 'created_at' => now()->subDays(31)]);
    $make('hibernated', ['last_accessed_at' => now()->subDays(5)]);
    $make('failed', ['last_accessed_at' => null, 'created_at' => now()->subDays(5)]);
    $make('destroyed', ['last_accessed_at' => now()->subDays(100)]);
    BranchDeployment::factory()->for($repository)->hibernated()->longLived()->create(['last_accessed_at' => now()->subDays(100)]);

    (new SweepExpiredDeploymentsJob)->handle();

    expect(Bus::dispatched(DestroyDeploymentJob::class)->pluck('deploymentId')->sort()->values()->all())->toBe([$stale->id, $neverOpened->id]);
});

it('clears share links that expired', function () {
    Bus::fake();
    $expired = BranchDeployment::factory()->running()->create(['public_share_token_hash' => 'somehash', 'public_share_expires_at' => now()->subHour()]);
    $open = BranchDeployment::factory()->running()->create(['public_share_token_hash' => 'otherhash', 'public_share_expires_at' => now()->addHour()]);

    (new SweepExpiredDeploymentsJob)->handle();

    expect($expired->fresh())->public_share_token_hash->toBeNull()->public_share_expires_at->toBeNull()
        ->and($open->fresh()->public_share_token_hash)->toBe('otherhash');
});
