<?php

use App\Channels\GitHub\AppService;
use App\Enums\DeploymentStatus;
use App\Models\BranchDeployment;
use App\Models\Repository;
use App\Services\DeploymentGitHubSync;
use App\Services\PreviewManifestResolver;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    config()->set('yak.channels.github.installation_id', 42);
    $this->github = $this->mock(AppService::class);
    $this->github->shouldReceive('getBranchHeadSha')->andReturn(null);
    $this->repository = Repository::factory()->create([
        'github_full_name' => 'acme/site',
        'preview_manifest' => ['port' => 8090, 'health_probe_path' => '/up'],
    ]);
});

/** @param  array<string, mixed>  $attributes */
function publishedPreview(array $attributes = []): BranchDeployment
{
    return BranchDeployment::factory()->for(test()->repository)->running()->create($attributes + [
        'github_deployment_id' => 987,
        'pr_number' => 7,
        'current_commit_sha' => 'abc123',
    ]);
}

function syncPreview(BranchDeployment $deployment, DeploymentStatus $status): void
{
    app(DeploymentGitHubSync::class)->sync($deployment, $status);
}

function resolvedPort(BranchDeployment $deployment, ?string $sha = null): int
{
    return app(PreviewManifestResolver::class)->for($deployment, $sha)->port;
}

it('creates the GitHub deployment when a preview starts for the first time', function () {
    $this->github->shouldReceive('createDeployment')->once()->with(42, 'acme/site', 'abc123', 'preview/feat/x', 'Yak preview deployment')->andReturn(555);
    $this->github->shouldReceive('createDeploymentStatus')->once()->with(42, 'acme/site', 555, 'in_progress', 'https://x.yak.example.com', null, 'Provisioning preview');
    $deployment = publishedPreview(['github_deployment_id' => null, 'branch_name' => 'feat/x', 'hostname' => 'x.yak.example.com']);

    syncPreview($deployment, DeploymentStatus::Starting);

    expect($deployment->fresh()->github_deployment_id)->toBe(555);
});

it('writes each status of a preview to GitHub', function (string $status, string $state, ?string $url, string $description) {
    $this->github->shouldReceive('createDeploymentStatus')->once()->with(42, 'acme/site', 987, $state, $url, null, $description);

    syncPreview(publishedPreview(['failure_reason' => 'boom', 'hostname' => 'x.yak.example.com']), DeploymentStatus::from($status));
})->with([
    ['starting', 'in_progress', null, ''],
    ['running', 'success', 'https://x.yak.example.com', ''],
    ['hibernated', 'inactive', null, ''],
    ['destroying', 'inactive', null, ''],
    ['failed', 'failure', null, 'boom'],
]);

it('shortens a long failure reason to the 140 characters GitHub accepts', function () {
    $this->github->shouldReceive('createDeploymentStatus')->once()
        ->with(42, 'acme/site', 987, 'failure', null, null, str_repeat('x', 137) . '...');

    syncPreview(publishedPreview(['failure_reason' => str_repeat('x', 200)]), DeploymentStatus::Failed);
});

it('writes nothing for a status without a GitHub counterpart, without a commit or without a deployment', function (array $attributes, DeploymentStatus $status) {
    $this->github->shouldNotReceive('createDeployment', 'createDeploymentStatus', 'deleteDeployment');

    syncPreview(publishedPreview($attributes), $status);
})->with([
    'pending' => [[], DeploymentStatus::Pending],
    'first start without a commit' => [['github_deployment_id' => null, 'current_commit_sha' => null], DeploymentStatus::Starting],
    'destroyed without a deployment' => [['github_deployment_id' => null], DeploymentStatus::Destroyed],
]);

it('marks the deployment inactive and deletes it when the preview is destroyed', function (bool $isPublic) {
    if ($isPublic) {
        $this->repository = Repository::factory()->public()->create(['github_full_name' => 'acme/site']);
    }
    $this->github->shouldReceive('createDeploymentStatus')->once()->with(42, 'acme/site', 987, 'inactive', null, null, '')->ordered();
    $this->github->shouldReceive('deleteDeployment')->once()->with(42, 'acme/site', 987)->ordered();
    $deployment = publishedPreview(['failure_reason' => 'Secret failure text']);

    syncPreview($deployment, DeploymentStatus::Destroyed);

    expect($deployment->fresh()->github_deployment_id)->toBeNull();
})->with(['private' => false, 'public by now' => true]);

it('writes no text or address to a public or unknown repository', function (string $visibility) {
    $this->repository = Repository::factory()->{$visibility}()->create();
    $this->github->shouldNotReceive('createDeployment', 'createDeploymentStatus', 'deleteDeployment');

    syncPreview(publishedPreview(['github_deployment_id' => null]), DeploymentStatus::Starting);
    syncPreview(publishedPreview(), DeploymentStatus::Running);
    syncPreview(publishedPreview(['failure_reason' => 'Secret failure text']), DeploymentStatus::Failed);
})->with(['public', 'unknownVisibility']);

it('keeps the id and logs it when GitHub refuses to delete the deployment', function () {
    $this->github->shouldReceive('createDeploymentStatus');
    $this->github->shouldReceive('deleteDeployment')->andThrow(new RuntimeException('refused'));
    $deployment = publishedPreview();
    Log::shouldReceive('channel')->with('yak')->andReturnSelf();
    Log::shouldReceive('warning')->once()->with('A GitHub deployment is left behind', ['deployment_id' => $deployment->id, 'github_deployment_id' => 987, 'repo' => 'acme/site', 'error' => 'refused']);

    expect(fn () => syncPreview($deployment, DeploymentStatus::Destroyed))->toThrow(RuntimeException::class, 'refused');

    expect($deployment->fresh()->github_deployment_id)->toBe(987);
});

it('previews with the recipe of the pull request that changes it, read once for each commit', function () {
    $this->github->shouldReceive('listPullRequestFilesOrFail')->twice()->with(42, 'acme/site', 7)
        ->andReturn([['filename' => '.yak/preview.yml', 'status' => 'modified']]);
    $this->github->shouldReceive('getFileContents')->once()->with(42, 'acme/site', '.yak/preview.yml', 'abc123')->andReturn("port: 9000\nhealth_probe_path: /up\n");
    $this->github->shouldReceive('getFileContents')->once()->with(42, 'acme/site', '.yak/preview.yml', 'newsha')->andReturn("port: 9100\nhealth_probe_path: /up\n");
    $deployment = publishedPreview();

    expect(resolvedPort($deployment))->toBe(9000)
        ->and(resolvedPort($deployment, 'newsha'))->toBe(9100)
        ->and(resolvedPort($deployment))->toBe(9000);
});

it('previews with the default branch recipe when the pull request has no usable one', function (array $files, ?string $content) {
    $this->github->shouldReceive('listPullRequestFilesOrFail')->once()->andReturn($files);
    $content === null
        ? $this->github->shouldNotReceive('getFileContents')
        : $this->github->shouldReceive('getFileContents')->once()->andReturn($content);
    $deployment = publishedPreview();

    expect(resolvedPort($deployment))->toBe(8090)
        // The answer is kept, so GitHub is asked once.
        ->and(resolvedPort($deployment))->toBe(8090);
})->with([
    'not changed' => [[['filename' => 'README.md', 'status' => 'modified']], null],
    'removed' => [[['filename' => '.yak/preview.yml', 'status' => 'removed']], null],
    'not readable as YAML' => [[['filename' => '.yak/preview.yml', 'status' => 'modified']], 'port: ['],
    'a wrong value' => [[['filename' => '.yak/preview.yml', 'status' => 'modified']], "port: nine\n"],
]);

it('asks GitHub for no recipe without a pull request, a commit or an installation', function (array $attributes, int $installation) {
    config()->set('yak.channels.github.installation_id', $installation);
    $this->github->shouldNotReceive('listPullRequestFilesOrFail', 'getFileContents');

    expect(resolvedPort(publishedPreview($attributes)))->toBe(8090);
})->with([
    'no pull request' => [['pr_number' => null], 42],
    'no commit' => [['current_commit_sha' => null], 42],
    'no installation' => [[], 0],
]);

it('reports a GitHub error, falls back and asks again the next time', function () {
    Exceptions::fake();
    $this->github->shouldReceive('listPullRequestFilesOrFail')->once()->andThrow(new RuntimeException('GitHub returned 500'));
    $this->github->shouldReceive('listPullRequestFilesOrFail')->once()->andReturn([['filename' => '.yak/preview.yml', 'status' => 'modified']]);
    $this->github->shouldReceive('getFileContents')->andReturn("port: 9000\nhealth_probe_path: /up\n");
    $deployment = publishedPreview();

    expect(resolvedPort($deployment))->toBe(8090)
        ->and(resolvedPort($deployment))->toBe(9000);
    Exceptions::assertReported(RuntimeException::class);
});
