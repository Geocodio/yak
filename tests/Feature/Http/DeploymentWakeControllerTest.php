<?php

use App\Models\BranchDeployment;
use App\Services\DeploymentContainerManager;
use App\Services\DeploymentWaker;
use App\Services\PreviewAccess;

beforeEach(function () {
    // Accept any IP as ingress for these HTTP tests. Real middleware is still
    // mounted, we just widen its CIDR to 0.0.0.0/0 for the test context.
    config()->set('yak.deployments.internal.ingress_ip_cidr', '0.0.0.0/0');
});

it('redirects anonymous visitors to a signed auth-bounce URL on the dashboard apex', function () {
    config()->set('app.url', 'https://yak.example.com');
    BranchDeployment::factory()->running()->create(['hostname' => 'anon.yak.example.com']);

    $response = $this->withHeaders([
        'X-Forwarded-Host' => 'anon.yak.example.com',
        'X-Forwarded-Uri' => '/docs/api',
    ])->get('/internal/deployments/wake');

    // Must be rooted at the apex — signature validation uses the
    // apex URL when the browser follows the bounce link.
    $response->assertRedirectContains('https://yak.example.com/deployments/auth-bounce');
    $response->assertRedirectContains('to=' . urlencode('https://anon.yak.example.com/docs/api'));
    $response->assertRedirectContains('signature=');
});

it('returns 404 + mascot page for an unknown hostname when authenticated', function () {
    $response = $this->withUnencryptedCookie(PreviewAccess::COOKIE_NAME, previewCookie('foo.yak.example.com'))
        ->get('/internal/deployments/wake', ['X-Forwarded-Host' => 'unknown.yak.example.com']);

    $response->assertStatus(404);
    $response->assertSee('No preview here');
    $response->assertSee('unknown.yak.example.com');
});

it('returns 401 + mascot page for an invalid share token', function () {
    BranchDeployment::factory()->running()->create(['hostname' => 'foo.yak.example.com']);

    $response = $this->withUnencryptedCookie(PreviewAccess::COOKIE_NAME, previewCookie('foo.yak.example.com'))->get(
        '/internal/deployments/wake',
        [
            'X-Forwarded-Host' => 'foo.yak.example.com',
            'X-Forwarded-Uri' => '/_share/notavalidtoken/docs',
        ],
    );

    $response->assertStatus(401);
    $response->assertSee("share link isn't valid", false);
    $response->assertSee('foo.yak.example.com');
});

it('returns upstream headers for a running deployment', function () {
    $deployment = BranchDeployment::factory()->running()->create(['hostname' => 'foo.yak.example.com']);

    $waker = Mockery::mock(DeploymentWaker::class);
    $this->app->instance(DeploymentWaker::class, $waker);
    $waker->shouldReceive('ensureReady')->andReturn([
        'state' => 'ready', 'host' => '10.0.0.5', 'port' => 8080,
    ]);

    $response = $this->withUnencryptedCookie(PreviewAccess::COOKIE_NAME, previewCookie('foo.yak.example.com'))
        ->get('/internal/deployments/wake', ['X-Forwarded-Host' => 'foo.yak.example.com']);

    $response->assertOk();
    $response->assertHeader('X-Upstream-Host', '10.0.0.5');
    $response->assertHeader('X-Upstream-Port', '8080');
    $response->assertHeader('X-Yak-Deployment-Id', (string) $deployment->id);
});

it('returns 425 + shim HTML when the wake is still pending', function () {
    BranchDeployment::factory()->hibernated()->create(['hostname' => 'foo.yak.example.com']);

    $waker = Mockery::mock(DeploymentWaker::class);
    $this->app->instance(DeploymentWaker::class, $waker);
    $waker->shouldReceive('ensureReady')->andReturn(['state' => 'pending']);

    $response = $this->withUnencryptedCookie(PreviewAccess::COOKIE_NAME, previewCookie('foo.yak.example.com'))
        ->get('/internal/deployments/wake', ['X-Forwarded-Host' => 'foo.yak.example.com']);

    $response->assertStatus(425);
    $response->assertHeaderMissing('X-Upstream-Host');
    $response->assertSee('Waking up the preview');
});

it('returns 502 + failed HTML when wake fails', function () {
    BranchDeployment::factory()->hibernated()->create(['hostname' => 'foo.yak.example.com']);

    $waker = Mockery::mock(DeploymentWaker::class);
    $this->app->instance(DeploymentWaker::class, $waker);
    $waker->shouldReceive('ensureReady')->andReturn(['state' => 'failed', 'reason' => 'boom']);

    $response = $this->withUnencryptedCookie(PreviewAccess::COOKIE_NAME, previewCookie('foo.yak.example.com'))
        ->get('/internal/deployments/wake', ['X-Forwarded-Host' => 'foo.yak.example.com']);

    $response->assertStatus(502);
    $response->assertSee('Preview unavailable');
});

it('updates last_accessed_at on every successful call', function () {
    $deployment = BranchDeployment::factory()->running()->create([
        'hostname' => 'foo.yak.example.com',
        'last_accessed_at' => now()->subHour(),
    ]);

    $waker = Mockery::mock(DeploymentWaker::class);
    $this->app->instance(DeploymentWaker::class, $waker);
    $waker->shouldReceive('ensureReady')->andReturn(['state' => 'ready', 'host' => '1.2.3.4', 'port' => 80]);

    $this->withUnencryptedCookie(PreviewAccess::COOKIE_NAME, previewCookie('foo.yak.example.com'))
        ->get('/internal/deployments/wake', ['X-Forwarded-Host' => 'foo.yak.example.com'])
        ->assertOk();

    expect($deployment->fresh()->last_accessed_at->diffInSeconds(now()))->toBeLessThan(5);
});

it('renders the host chip and elapsed timer on the waking page', function () {
    $deployment = BranchDeployment::factory()->hibernated()->create([
        'hostname' => 'foo.yak.example.com',
        'branch_name' => 'update-contact-page-design',
    ]);

    $waker = Mockery::mock(DeploymentWaker::class);
    $this->app->instance(DeploymentWaker::class, $waker);
    $waker->shouldReceive('ensureReady')->andReturn(['state' => 'pending']);

    $this->withUnencryptedCookie(PreviewAccess::COOKIE_NAME, previewCookie('foo.yak.example.com'))
        ->get('/internal/deployments/wake', ['X-Forwarded-Host' => 'foo.yak.example.com'])
        ->assertStatus(425)
        ->assertSee('Waking up the preview')
        ->assertSee('class="hostchip" title="foo.yak.example.com"', false)
        ->assertSee($deployment->repository->name)
        ->assertSee('update-contact-page-design')
        ->assertSee('<noscript><meta http-equiv="refresh"', false)
        ->assertSee('data-testid="elapsed"', false);
});

function appManifestDeployment(?array $apps): BranchDeployment
{
    $manifest = ['port' => 3000, 'health_probe_path' => '/'];
    if ($apps !== null) {
        $manifest['apps'] = $apps;
    }
    $deployment = BranchDeployment::factory()->running()->create(['hostname' => 'foo.yak.example.com', 'preview_manifest' => $manifest]);
    $manager = Mockery::mock(DeploymentContainerManager::class);
    $manager->shouldReceive('resolveContainerIp')->andReturn('10.0.0.5');
    app()->instance(DeploymentContainerManager::class, $manager);

    return $deployment;
}

function wakeAppHost($test, string $host)
{
    return $test->withUnencryptedCookie(PreviewAccess::COOKIE_NAME, previewCookie($host))
        ->get('/internal/deployments/wake', ['X-Forwarded-Host' => $host]);
}

it('routes an app host to the port of that app', function () {
    appManifestDeployment([['name' => 'web', 'default' => true], ['name' => 'api', 'port' => 5173]]);

    wakeAppHost($this, 'foo--api.yak.example.com')->assertOk()->assertHeader('X-Upstream-Port', '5173');
});

it('routes an app without a port to the manifest port', function () {
    appManifestDeployment([['name' => 'web', 'default' => true], ['name' => 'docs']]);

    wakeAppHost($this, 'foo--docs.yak.example.com')->assertOk()->assertHeader('X-Upstream-Port', '3000');
});

it('answers an undeclared app like an unknown host', function () {
    appManifestDeployment([['name' => 'web', 'default' => true], ['name' => 'api', 'port' => 5173]]);

    wakeAppHost($this, 'foo--nope.yak.example.com')->assertNotFound()->assertHeaderMissing('X-Upstream-Port');
});

it('answers the manifest port for a manifest without apps', function () {
    appManifestDeployment(null);

    wakeAppHost($this, 'foo.yak.example.com')->assertOk()->assertHeader('X-Upstream-Port', '3000');
    wakeAppHost($this, 'foo--api.yak.example.com')->assertNotFound();
});

it('routes the base host to the port of the default app', function () {
    appManifestDeployment([['name' => 'web', 'default' => true, 'port' => 4000], ['name' => 'api']]);

    wakeAppHost($this, 'foo.yak.example.com')->assertOk()->assertHeader('X-Upstream-Port', '4000');
});

it('answers a --default host like an unknown host when the manifest declares no apps', function () {
    appManifestDeployment(null);

    wakeAppHost($this, 'foo--default.yak.example.com')->assertNotFound()->assertHeaderMissing('X-Upstream-Port');
});

it('answers a host named after the default app like an unknown host', function () {
    appManifestDeployment([['name' => 'web', 'default' => true], ['name' => 'api']]);

    wakeAppHost($this, 'foo--web.yak.example.com')->assertNotFound()->assertHeaderMissing('X-Upstream-Port');
});
