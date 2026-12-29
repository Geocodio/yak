<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Jobs\Deployments\BackfillOpenPrDeploymentsJob;
use App\Jobs\Deployments\DeployBranchJob;
use App\Jobs\Deployments\RebuildDeploymentJob;
use App\Jobs\Deployments\RebuildRepositoryDeploymentsJob;
use App\Models\BranchDeployment;
use App\Models\Repository;
use Illuminate\Support\Facades\Bus;

beforeEach(fn () => Bus::fake());

function infraPreviewRepository(string $slug, array $attributes = []): Repository
{
    return Repository::factory()->create(['slug' => $slug, 'deployments_enabled' => true, 'setup_status' => 'ready', 'current_template_version' => 1, ...$attributes]);
}

function infraOpenPullRequest(string $slug, string $branch): array
{
    return ['number' => 1, 'head' => ['ref' => $branch, 'sha' => 'abc', 'repo' => ['full_name' => $slug]]];
}

it('creates the missing previews of open pull requests in repositories that can have them', function () {
    config()->set('yak.channels.github.installation_id', 12345);
    $failing = infraPreviewRepository('acme/failing');
    $healthy = infraPreviewRepository('acme/healthy');
    infraPreviewRepository('acme/disabled', ['deployments_enabled' => false]);
    infraPreviewRepository('acme/setting-up', ['setup_status' => 'pending']);
    infraPreviewRepository('acme/without-template', ['current_template_version' => 0]);
    $github = $this->mock(GitHubAppService::class);
    $github->shouldReceive('listOpenPullRequests')->once()->with(12345, 'acme/failing')->andThrow(new RuntimeException('GitHub 500'));
    $github->shouldReceive('listOpenPullRequests')->once()->with(12345, 'acme/healthy')->andReturn([infraOpenPullRequest('acme/healthy', 'feature-x')]);

    app()->call([new BackfillOpenPrDeploymentsJob, 'handle']);

    expect(BranchDeployment::get(['repository_id', 'branch_name'])->toArray())->toBe([['repository_id' => $healthy->id, 'branch_name' => 'feature-x']])
        ->and($failing->id)->toBeLessThan($healthy->id);
    Bus::assertDispatched(DeployBranchJob::class, 1);
});

it('rebuilds every live preview of one repository', function () {
    $repository = Repository::factory()->create();
    $live = BranchDeployment::factory()->for($repository)->count(3)->running()->create();
    BranchDeployment::factory()->for($repository)->destroyed()->create();
    BranchDeployment::factory()->running()->create();

    (new RebuildRepositoryDeploymentsJob($repository->id))->handle();

    expect(Bus::dispatched(RebuildDeploymentJob::class)->pluck('deploymentId')->sort()->values()->all())->toBe($live->pluck('id')->all());
});
