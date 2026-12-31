<?php

use App\Jobs\Deployments\DestroyDeploymentJob;
use App\Jobs\Deployments\RebuildDeploymentJob;
use App\Models\BranchDeployment;
use App\Models\DeploymentLog;
use App\Models\Repository;
use App\Models\User;
use App\Services\DeploymentShareTokens;
use Illuminate\Support\Facades\Bus;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

/** @return list<string> the branches of the list, in the order shown */
function listedDeploymentBranches(array $query = []): array
{
    return array_column(test()->get(route('deployments', $query))->assertOk()->inertiaProps('deployments.data'), 'branch');
}

function deploymentProps(BranchDeployment $deployment, string $prop): mixed
{
    return test()->get(route('deployments.show', $deployment))->assertOk()->inertiaProps($prop);
}

it('lists the active deployments with what each row shows', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/site']);
    $deployment = BranchDeployment::factory()->for($repository)->running()->longLived(720)->create([
        'branch_name' => 'feat/keep-alive', 'hostname' => 'keep.yak.example.com', 'last_accessed_at' => now()->subSeconds(60),
    ]);
    BranchDeployment::factory()->destroyed()->create();
    BranchDeployment::factory()->create(['status' => 'destroying']);

    $this->get(route('deployments'))->assertInertia(fn (Assert $page) => $page
        ->component('Deployments/Index')
        ->where('deployments.data', [[
            'id' => $deployment->public_id, 'repoSlug' => 'acme/site', 'branch' => 'feat/keep-alive', 'status' => 'running',
            'statusLabel' => 'Running', 'tone' => 'ok', 'hostname' => 'keep.yak.example.com', 'lastAccessedAgo' => '1 minute ago',
            'longLived' => true, 'hibernatesAfter' => '12 hours',
        ]])
        ->where('filters.scope', 'active')
        ->where('filters.status', [])
        ->where('filters.options.repos', fn ($repos) => $repos->contains('acme/site'))
        ->where('filters.options.statuses', fn ($statuses) => $statuses->pluck('value')->all() === ['running', 'starting', 'pending', 'failed', 'hibernated', 'destroying', 'destroyed']));
});

it('filters and sorts the list', function () {
    $site = Repository::factory()->create(['slug' => 'acme/site']);
    $api = Repository::factory()->create(['slug' => 'acme/api']);
    BranchDeployment::factory()->for($site)->running()->create(['branch_name' => 'b', 'last_accessed_at' => now()->subDay()]);
    BranchDeployment::factory()->for($api)->hibernated()->create(['branch_name' => 'c', 'last_accessed_at' => now()->subHour()]);
    BranchDeployment::factory()->for($site)->destroyed()->create(['branch_name' => 'a', 'last_accessed_at' => null]);

    expect(listedDeploymentBranches())->toBe(['c', 'b'])
        ->and(listedDeploymentBranches(['sort' => 'branch']))->toBe(['b', 'c'])
        ->and(listedDeploymentBranches(['status' => 'all', 'sort' => 'branch']))->toBe(['a', 'b', 'c'])
        ->and(listedDeploymentBranches(['status' => 'hibernated']))->toBe(['c'])
        ->and(listedDeploymentBranches(['repo' => 'acme/site']))->toBe(['b']);

    $filtered = $this->get(route('deployments', ['status' => 'hibernated']))->inertiaProps();
    expect($filtered['filters']['status'])->toBe(['hibernated'])
        ->and($filtered['deployments']['data'][0]['longLived'])->toBeFalse();
});

it('orders the groups the person chose before the sort', function (string $group, array $branches) {
    $statuses = ['destroyed', 'destroying', 'hibernated', 'failed', 'pending', 'starting', 'running'];
    foreach ($statuses as $place => $status) {
        BranchDeployment::factory()->for(Repository::factory()->create(['slug' => "acme/{$place}"]))
            ->create(['status' => $status, 'branch_name' => $status]);
    }
    $this->actingAs(User::factory()->create(['list_arrangements' => ['deployments' => ['group' => $group]]]));

    expect(listedDeploymentBranches(['status' => 'all', 'sort' => 'branch']))->toBe($branches);
})->with([
    'by status' => ['status', ['running', 'starting', 'pending', 'failed', 'hibernated', 'destroying', 'destroyed']],
    'by repository' => ['repo', ['destroyed', 'destroying', 'hibernated', 'failed', 'pending', 'starting', 'running']],
]);

it('serves the list in pages of 25 that merge into the loaded ones', function () {
    BranchDeployment::factory()->running()->count(26)->create();

    $version = $this->get(route('deployments'), ['X-Inertia' => 'true'])->headers->get('X-Inertia-Version');
    $response = $this->get(route('deployments', ['page' => 2]), [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => $version,
        'X-Inertia-Partial-Data' => 'deployments',
        'X-Inertia-Partial-Component' => 'Deployments/Index',
    ])->assertOk()->json();

    expect($response['mergeProps'])->toContain('deployments.data')
        ->and($response['matchPropsOn'])->toContain('deployments.data.id')
        ->and($response['scrollProps']['deployments'])->toMatchArray(['pageName' => 'page', 'previousPage' => 1, 'nextPage' => null, 'currentPage' => 2])
        ->and($response['props']['deployments']['data'])->toHaveCount(1);
});

it('shows a deployment to a person who manages its repository', function () {
    config(['yak.deployments.destroy_days' => 9]);
    $sha = 'eb18bab0f4c1d2e3f4a5b6c7d8e9f0a1b2c3d4e5';
    $repository = Repository::factory()->create([
        'slug' => 'acme/site', 'github_full_name' => 'acme/site', 'current_template_version' => 4,
        'preview_manifest' => ['port' => 3000, 'health_probe_path' => '/up', 'cold_start' => 'up', 'checkout_refresh' => 'pull', 'wake_timeout_seconds' => 90],
    ]);
    $deployment = BranchDeployment::factory()->for($repository)->running()->create([
        'hostname' => 'foo.yak.example.com', 'branch_name' => 'release/1.0', 'current_commit_sha' => $sha, 'template_version' => 3,
        'last_accessed_at' => now()->subSeconds(59), 'failure_reason' => 'from an earlier try',
    ]);
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    $this->get(route('deployments.show', $deployment))->assertInertia(fn (Assert $page) => $page
        ->component('Deployments/Show')
        ->where('deployment', [
            'id' => $deployment->public_id, 'hostname' => 'foo.yak.example.com', 'url' => 'https://foo.yak.example.com', 'repoSlug' => 'acme/site',
            'branch' => 'release/1.0', 'status' => 'running', 'statusLabel' => 'Running', 'tone' => 'ok', 'commit' => 'eb18bab0f4',
            'commitUrl' => "https://github.com/acme/site/commit/{$sha}", 'templateVersion' => 3, 'repoTemplateVersion' => 4,
            'lastAccessedAgo' => 'less than a minute ago', 'failure' => null,
        ])
        ->where('hibernation', ['longLived' => false, 'autoLongLived' => true, 'timeout' => '15m', 'destroyDays' => 9])
        ->where('manifest', ['port' => 3000, 'healthProbePath' => '/up', 'coldStart' => 'up', 'checkoutRefresh' => 'pull', 'wakeTimeoutSeconds' => 90])
        ->where('shareLink', null)
        ->where('mintedUrl', null)
        ->where('apps', [['name' => 'default', 'url' => 'https://foo.yak.example.com', 'shareUrl' => null, 'isDefault' => true, 'needsRebuild' => false]]));
});

it('does not count a feature branch as one that stays on by itself', function () {
    $deployment = BranchDeployment::factory()->running()->create(['branch_name' => 'feat/x']);

    expect(deploymentProps($deployment, 'hibernation')['autoLongLived'])->toBeFalse();
});

it('shows a deployment a person keeps on as long-lived', function () {
    $deployment = BranchDeployment::factory()->running()->longLived(720)->create(['branch_name' => 'feat/x']);

    expect(deploymentProps($deployment, 'hibernation'))->toMatchArray(['longLived' => true, 'autoLongLived' => false, 'timeout' => '12h']);
});

it('gives a person who cannot manage the repository no recipe to edit', function () {
    $deployment = BranchDeployment::factory()->running()->create(['preview_manifest' => ['port' => 3000]]);

    expect(deploymentProps($deployment, 'manifest'))->toBeNull();
});

it('sends the web view of the phone app no controls and no share address', function () {
    $deployment = BranchDeployment::factory()->running()->create();
    [$person, $device] = embedPhone();
    $person->forceFill(['is_admin' => true])->save();
    actingAsEmbed([...embedSessionData($person, $device), 'mintedUrl' => 'https://secret', 'mintedToken' => 'secret']);

    $this->get(route('app.embed.deployments.show', $deployment))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->missing('hibernation')->missing('manifest')->missing('shareLink')->missing('mintedUrl')
            ->where('apps.0.shareUrl', null));
});

it('shows the status, the failure and how often to ask again', function (string $status, string $label, string $tone, ?string $failure, int $interval) {
    $deployment = BranchDeployment::factory()->create(['status' => $status, 'failure_reason' => 'boom']);

    $this->get(route('deployments.show', $deployment))->assertInertia(fn (Assert $page) => $page
        ->where('deployment.status', $status)
        ->where('deployment.statusLabel', $label)
        ->where('deployment.tone', $tone)
        ->where('deployment.failure', $failure)
        ->where('deployment.commit', null)
        ->where('deployment.commitUrl', null)
        ->where('deployment.lastAccessedAgo', null)
        ->where('pollInterval', $interval));
})->with([
    ['pending', 'Pending', 'info', null, 2000],
    ['starting', 'Starting', 'info', null, 2000],
    ['running', 'Running', 'ok', null, 15000],
    ['hibernated', 'Hibernated', 'warn', null, 15000],
    ['destroying', 'Destroying', 'idle', null, 2000],
    ['destroyed', 'Destroyed', 'idle', null, 15000],
    ['failed', 'Failed', 'fail', 'boom', 15000],
]);

it('shows the newest 200 log lines, oldest first, with their output', function () {
    $deployment = BranchDeployment::factory()->running()->create();
    foreach (range(1, 200) as $number) {
        DeploymentLog::record($deployment, 'info', 'lifecycle', "line {$number}");
    }
    DeploymentLog::record($deployment, 'error', 'fetch', 'line 201')->chunks()->createMany([
        ['chunk' => 'first ', 'created_at' => now()],
        ['chunk' => 'second', 'created_at' => now()],
    ]);

    $logs = deploymentProps($deployment, 'logs');

    expect($logs)->toHaveCount(200)
        ->and($logs[0]['message'])->toBe('line 2')
        ->and($logs[199])->toBe(['at' => now()->format('H:i:s'), 'phase' => 'fetch', 'message' => 'line 201', 'output' => 'first second', 'error' => true])
        ->and($logs[0]['error'])->toBeFalse();
});

it('lists each app with its own address and share link, the default first', function () {
    config(['yak.deployments.hostname_suffix' => 'yak.example.com']);
    $long = str_repeat('a', 62);
    $deployment = BranchDeployment::factory()->running()->create([
        'hostname' => 'foo.yak.example.com',
        'preview_manifest' => ['port' => 3000, 'apps' => [['name' => 'api'], ['name' => 'web', 'default' => true, 'port' => 8081], ['name' => $long]]],
    ]);

    $this->actingAs(User::factory()->create(['is_admin' => true]));
    $this->get(route('deployments.show', $deployment))->assertInertia(fn (Assert $page) => $page
        ->where('manifest.port', 8081)
        ->where('apps.0', ['name' => 'web', 'url' => 'https://foo.yak.example.com', 'shareUrl' => null, 'isDefault' => true, 'needsRebuild' => false])
        ->where('apps.1.url', 'https://foo--api.yak.example.com')
        ->where('apps.2', ['name' => $long, 'url' => null, 'shareUrl' => null, 'isDefault' => false, 'needsRebuild' => true]));

    $this->post(route('deployments.share.store', $deployment), ['expires_in_days' => 7])
        ->assertRedirect(route('deployments.show', $deployment))
        ->assertSessionHas('success', 'Share link created.');

    $shown = $this->get(route('deployments.show', $deployment))->inertiaProps();
    $token = str($shown['mintedUrl'])->after('https://foo.yak.example.com/_share/')->before('/')->toString();

    expect(app(DeploymentShareTokens::class)->verify($deployment->fresh(), $token))->toBeTrue()
        ->and($shown['mintedUrl'])->toBe("https://foo.yak.example.com/_share/{$token}/")
        ->and(array_column($shown['apps'], 'shareUrl'))->toBe(["https://foo.yak.example.com/_share/{$token}/", "https://foo--api.yak.example.com/_share/{$token}/", null])
        ->and($shown['shareLink'])->toBe(['active' => true, 'expiresAgo' => '1 week from now']);

    // The address is flashed, so the next visit does not have it.
    expect(deploymentProps($deployment, 'mintedUrl'))->toBeNull()
        ->and(deploymentProps($deployment, 'apps.0.shareUrl'))->toBeNull();

    $this->delete(route('deployments.share.destroy', $deployment))
        ->assertRedirect(route('deployments.show', $deployment))
        ->assertSessionHas('success', 'Share link revoked.');

    expect($deployment->fresh()->public_share_token_hash)->toBeNull();
});

it('queues a rebuild or a destroy, also for a destroyed deployment', function (string $verb, string $route, string $job, string $message) {
    Bus::fake();
    $deployment = BranchDeployment::factory()->destroyed()->create();

    $this->{$verb}(route($route, $deployment))
        ->assertRedirect(route('deployments.show', $deployment))
        ->assertSessionHas('success', $message);

    Bus::assertDispatched($job, fn ($dispatched) => $dispatched->deploymentId === $deployment->id);
})->with([
    'rebuild' => ['post', 'deployments.rebuild', RebuildDeploymentJob::class, 'Rebuild queued.'],
    'destroy' => ['delete', 'deployments.destroy', DestroyDeploymentJob::class, 'Destroy queued.'],
]);

it('saves how long a deployment stays awake', function (array $stored, array $input, bool $longLived, ?int $minutes, string $message) {
    $deployment = BranchDeployment::factory()->running()->create($stored);

    $this->patch(route('deployments.hibernation.update', $deployment), $input)
        ->assertRedirect(route('deployments.show', $deployment))
        ->assertSessionHas('success', $message);

    expect($deployment->fresh()->long_lived)->toBe($longLived)
        ->and($deployment->fresh()->idle_timeout_minutes)->toBe($minutes);
})->with([
    'marked long-lived' => [['long_lived' => false], ['long_lived' => true], true, null, 'Marked as long-lived.'],
    'reverted, custom time cleared' => [['long_lived' => true, 'idle_timeout_minutes' => 720], ['long_lived' => false, 'timeout' => '2w'], false, null, 'Reverted to standard hibernation.'],
    'custom time' => [['long_lived' => true], ['long_lived' => true, 'timeout' => ' 2w '], true, 20160, 'Hibernation timeout updated.'],
    'custom time kept' => [['long_lived' => true, 'idle_timeout_minutes' => 720], ['long_lived' => true], true, 720, 'Hibernation timeout updated.'],
]);

it('refuses a duration it cannot read and saves nothing', function () {
    $deployment = BranchDeployment::factory()->running()->longLived(720)->create();

    $this->patch(route('deployments.hibernation.update', $deployment), ['long_lived' => true, 'timeout' => 'nonsense'])
        ->assertSessionHasErrors(['timeout' => 'Enter a duration like 3d, 12h, or 2w.']);

    expect($deployment->fresh()->idle_timeout_minutes)->toBe(720);
});
