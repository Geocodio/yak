<?php

use App\DataTransferObjects\PreviewManifest;
use App\Models\BranchDeployment;
use App\Models\Repository;
use App\Services\BranchDeploymentProvisioner;
use App\Services\PreviewManifestResolver;
use App\Support\PreviewHost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('creates a deployment with a natural hostname', function () {
    $repo = Repository::factory()->create([
        'slug' => 'example-repo',
        'current_template_version' => 3,
    ]);

    $deployment = app(BranchDeploymentProvisioner::class)->provision($repo, 'feat/tailwind-v4-upgrade');

    expect($deployment->hostname)->toBe('example-repo-feat-tailwind-v4-upgrade.yak.example.com');
    expect($deployment->template_version)->toBe(3);
    expect($deployment->container_name)->toStartWith('deploy-');
});

it('appends a 4-char collision suffix when hostname is taken', function () {
    $repo1 = Repository::factory()->create(['slug' => 'foo']);
    $repo2 = Repository::factory()->create(['slug' => 'foo-bar']);

    app(BranchDeploymentProvisioner::class)->provision($repo1, 'bar-baz');
    // Same resulting hostname: 'foo-bar-baz.yak.example.com' would collide
    $deployment = app(BranchDeploymentProvisioner::class)->provision($repo2, 'baz');

    expect($deployment->hostname)->not->toBe('foo-bar-baz.yak.example.com');
    expect($deployment->hostname)->toStartWith('foo-bar-baz-');
});

it('is idempotent: repeat provision for the same (repo, branch) returns the existing row', function () {
    $repo = Repository::factory()->create(['slug' => 'foo']);

    $first = app(BranchDeploymentProvisioner::class)->provision($repo, 'feat/x');
    $second = app(BranchDeploymentProvisioner::class)->provision($repo, 'feat/x');

    expect($second->id)->toBe($first->id);
});

it('auto-flags release branches as long-lived', function () {
    config()->set('yak.deployments.release_branch_prefix', 'release/');
    $repo = Repository::factory()->create(['slug' => 'foo']);

    $release = app(BranchDeploymentProvisioner::class)->provision($repo, 'release/1.0');
    $normal = app(BranchDeploymentProvisioner::class)->provision($repo, 'feat/x');

    expect($release->long_lived)->toBeTrue();
    expect($normal->long_lived)->toBeFalse();
});

it('does not re-flag an existing row whose long_lived was overridden', function () {
    config()->set('yak.deployments.release_branch_prefix', 'release/');
    $repo = Repository::factory()->create(['slug' => 'foo']);

    // Pre-existing row for a release branch that the user turned off.
    $existing = BranchDeployment::factory()->create([
        'repository_id' => $repo->id,
        'branch_name' => 'release/1.0',
        'long_lived' => false,
    ]);

    $result = app(BranchDeploymentProvisioner::class)->provision($repo, 'release/1.0');

    expect($result->id)->toBe($existing->id);
    expect($result->long_lived)->toBeFalse();
});

it('sizes the hostname for the apps of the repository recipe', function () {
    $repo = Repository::factory()->create([
        'slug' => 'example-repo',
        'preview_manifest' => ['port' => 3000, 'apps' => [['name' => 'web', 'default' => true], ['name' => 'dashboard']]],
    ]);

    $deployment = app(BranchDeploymentProvisioner::class)->provision($repo, str_repeat('long-branch-', 6));

    expect(strlen(explode('.', $deployment->hostname)[0]))->toBeLessThanOrEqual(63 - strlen('--dashboard'));
});

it('sizes the hostname for the apps of the recipe a pull request changes', function () {
    $repo = Repository::factory()->create(['slug' => 'example-repo', 'preview_manifest' => ['port' => 3000]]);
    $resolver = Mockery::mock(PreviewManifestResolver::class);
    $resolver->shouldReceive('for')->once()->with(Mockery::on(fn (BranchDeployment $candidate): bool => $candidate->pr_number === 7 && $candidate->current_commit_sha === 'abc123'))
        ->andReturn(PreviewManifest::fromArray(['port' => 3000, 'apps' => [['name' => 'web', 'default' => true], ['name' => 'dashboard']]]));

    $deployment = (new BranchDeploymentProvisioner($resolver))->provision($repo, str_repeat('long-branch-', 6), 7, null, 'abc123');

    expect(strlen(explode('.', $deployment->hostname)[0]))->toBeLessThanOrEqual(63 - strlen('--dashboard'));
});

it('gives a deployment a fresh hostname when an app no longer fits', function () {
    $repo = Repository::factory()->create(['slug' => 'example-repo']);
    $deployment = app(BranchDeploymentProvisioner::class)->provision($repo, str_repeat('long-branch-', 6));
    $manifest = PreviewManifest::fromArray(['port' => 3000, 'apps' => [['name' => 'web', 'default' => true], ['name' => 'dashboard']]]);
    $old = $deployment->hostname;

    app(BranchDeploymentProvisioner::class)->refitHostname($deployment, $manifest);

    expect($deployment->fresh()->hostname)->not->toBe($old)
        ->and(PreviewHost::appHostnameFits($deployment->fresh()->hostname, 'dashboard'))->toBeTrue();
});

it('keeps the hostname when every app fits', function () {
    $repo = Repository::factory()->create(['slug' => 'example-repo']);
    $deployment = app(BranchDeploymentProvisioner::class)->provision($repo, 'short');
    $manifest = PreviewManifest::fromArray(['port' => 3000, 'apps' => [['name' => 'web', 'default' => true], ['name' => 'api']]]);

    app(BranchDeploymentProvisioner::class)->refitHostname($deployment, $manifest);

    expect($deployment->fresh()->hostname)->toBe($deployment->hostname);
});
