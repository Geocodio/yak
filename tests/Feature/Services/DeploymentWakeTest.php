<?php

use App\Enums\DeploymentStatus;
use App\Jobs\Deployments\DeployBranchJob;
use App\Jobs\Deployments\WakeHibernatedDeploymentJob;
use App\Models\BranchDeployment;
use App\Models\User;
use App\Services\DeploymentContainerManager;
use App\Services\DeploymentWaker;
use App\Services\PreviewAccess;
use App\Services\PreviewManifestResolver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->manager = $this->mock(DeploymentContainerManager::class);
    $this->manager->shouldNotReceive('start', 'applyCheckoutRefresh');
    $this->manager->shouldReceive('resolveContainerIp')->andReturn('10.0.0.5');
});

/** @return array<string, mixed> */
function wake(BranchDeployment $deployment, ?string $app = null): array
{
    return app(DeploymentWaker::class)->ensureReady($deployment, $app);
}

/** A destroyed preview of a pull request, in a repository with previews on or off. */
function destroyedPreview(string $pullRequestState = 'open', bool $isEnabled = true, string $hostname = 'gone.yak.example.com'): BranchDeployment
{
    $deployment = BranchDeployment::factory()->destroyed()->create(['pr_state' => $pullRequestState, 'hostname' => $hostname, 'failure_reason' => 'old']);
    $deployment->repository->update(['deployments_enabled' => $isEnabled]);

    return $deployment->fresh();
}

it('answers for a preview by its status, without starting it in the request', function (string $status, ?string $failure, array $answer) {
    $deployment = BranchDeployment::factory()->create(['status' => $status, 'failure_reason' => $failure]);

    expect(wake($deployment))->toBe($answer);

    Queue::assertNothingPushed();
})->with([
    ['running', null, ['state' => 'ready', 'host' => '10.0.0.5', 'port' => 80]],
    ['pending', null, ['state' => 'pending']],
    ['starting', null, ['state' => 'pending']],
    ['failed', 'something blew up', ['state' => 'failed', 'reason' => 'something blew up']],
    ['failed', null, ['state' => 'failed', 'reason' => 'Previous wake failed.']],
    ['destroying', null, ['state' => 'failed', 'reason' => 'Deployment has been destroyed.']],
    ['destroyed', null, ['state' => 'failed', 'reason' => 'Deployment has been destroyed.']],
]);

it('serves each app on the port of the recipe the preview last ran, without asking GitHub', function () {
    $this->mock(PreviewManifestResolver::class)->shouldNotReceive('for', 'manifestFor');
    $deployment = BranchDeployment::factory()->running()->create([
        'pr_number' => 92,
        'preview_manifest' => ['port' => 9100, 'apps' => [['name' => 'web', 'default' => true], ['name' => 'api', 'port' => 5173]]],
    ]);

    expect(wake($deployment)['port'])->toBe(9100)
        ->and(wake($deployment, 'api')['port'])->toBe(5173)
        ->and(wake($deployment, 'admin'))->toBe(['state' => 'unknown_app'])
        ->and(wake($deployment, 'web'))->toBe(['state' => 'unknown_app']);
});

it('wakes a hibernated preview once', function () {
    $deployment = BranchDeployment::factory()->hibernated()->create();
    $stale = $deployment->fresh();

    expect(wake($deployment))->toBe(['state' => 'pending'])
        ->and(wake($stale))->toBe(['state' => 'pending']);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Starting)
        ->and($deployment->fresh()->last_accessed_at->toDateTimeString())->toBe(now()->toDateTimeString())
        ->and($deployment->logs()->where('phase', 'lifecycle')->pluck('message')->all())->toBe(['Waking from hibernation']);
    Queue::assertPushed(WakeHibernatedDeploymentJob::class, 1);
    Queue::assertPushed(WakeHibernatedDeploymentJob::class, fn ($job) => $job->deploymentId === $deployment->id);
});

it('leaves a hibernated preview to the request that holds the wake lock', function () {
    $deployment = BranchDeployment::factory()->hibernated()->create();
    Cache::lock("yak:wake:{$deployment->id}", 30)->get();

    expect(wake($deployment))->toBe(['state' => 'pending']);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Hibernated);
    Queue::assertNothingPushed();
});

it('rebuilds a destroyed preview of an open pull request once, also after the lock expires', function () {
    $stale = destroyedPreview();
    Cache::lock("yak:redeploy:{$stale->id}", 30)->get();

    expect(wake($stale->fresh()))->toBe(['state' => 'pending']);
    Queue::assertNothingPushed();

    foreach (range(1, 3) as $request) {
        Cache::lock("yak:redeploy:{$stale->id}")->forceRelease();
        expect(wake(clone $stale))->toBe(['state' => 'pending']);
    }

    $rebuilt = $stale->fresh();
    expect($rebuilt->status)->toBe(DeploymentStatus::Pending)
        ->and($rebuilt->container_name)->not->toBe($stale->container_name)
        ->and($rebuilt->failure_reason)->toBeNull()
        ->and($rebuilt->logs()->pluck('message')->all())->toBe(['Rebuilding destroyed deployment'])
        ->and(wake($rebuilt))->toBe(['state' => 'pending']);
    Queue::assertPushed(DeployBranchJob::class, 1);
    Queue::assertPushed(DeployBranchJob::class, fn ($job) => $job->deploymentId === $stale->id);
});

it('does not rebuild for a closed pull request or a repository with previews off', function () {
    $closed = destroyedPreview('closed');
    $disabled = destroyedPreview(isEnabled: false, hostname: 'off.yak.example.com');

    expect(wake($closed)['state'])->toBe('failed')
        ->and(wake($disabled)['state'])->toBe('failed');
    Queue::assertNothingPushed();
});

it('does not rebuild when the pull request closed or previews were turned off after the row was read', function () {
    $closedSince = destroyedPreview()->load('repository');
    BranchDeployment::where('id', $closedSince->id)->update(['pr_state' => 'closed']);
    $disabledSince = destroyedPreview(hostname: 'off.yak.example.com')->load('repository');
    $disabledSince->repository->fresh()->update(['deployments_enabled' => false]);

    wake($closedSince);
    wake($disabledSince);

    Queue::assertNothingPushed();
    expect($closedSince->fresh()->status)->toBe(DeploymentStatus::Destroyed)
        ->and($disabledSince->fresh()->status)->toBe(DeploymentStatus::Destroyed);
});

it('tells the preview host that a rebuildable destroyed preview is on its way', function () {
    config()->set('yak.deployments.internal.ingress_ip_cidr', '0.0.0.0/0');
    destroyedPreview('closed', hostname: 'closed.yak.example.com');
    destroyedPreview(hostname: 'open.yak.example.com');
    $this->actingAs(User::factory()->create());

    $this->get('/internal/deployments/status?host=open.yak.example.com')->assertJson(['state' => 'pending']);
    $this->get('/internal/deployments/status?host=closed.yak.example.com')->assertJson(['state' => 'failed']);

    $this->withUnencryptedCookie(PreviewAccess::COOKIE_NAME, previewCookie('open.yak.example.com'))
        ->get('/internal/deployments/wake', ['X-Forwarded-Host' => 'open.yak.example.com', 'X-Forwarded-Uri' => '/'])
        ->assertStatus(425);
    Queue::assertPushed(DeployBranchJob::class, 1);
});
