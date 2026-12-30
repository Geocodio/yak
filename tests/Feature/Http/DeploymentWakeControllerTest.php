<?php

use App\Jobs\Deployments\WakeHibernatedDeploymentJob;
use App\Models\BranchDeployment;
use App\Models\User;
use App\Services\DeploymentContainerManager;
use App\Services\PreviewAccess;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

function wakePreview(string $host = 'foo.yak.example.com', ?string $cookie = null, string $uri = '/'): TestResponse
{
    if ($cookie !== null) {
        test()->withUnencryptedCookie(PreviewAccess::COOKIE_NAME, $cookie);
    }

    return test()->get('/internal/deployments/wake', ['X-Forwarded-Host' => $host, 'X-Forwarded-Uri' => $uri]);
}

it('bounces a visitor without credentials to a signed link on the dashboard', function () {
    config()->set('app.url', 'https://yak.example.com');
    config()->set('yak.deployments.hostname_suffix', 'yak.example.com');
    $deployment = BranchDeployment::factory()->running()->create(['hostname' => 'foo.yak.example.com', 'last_accessed_at' => now()->subHour()]);
    // A dashboard session is not a credential on a preview host.
    $this->actingAs(User::factory()->create());

    $location = (string) wakePreview(uri: '/docs/api')->assertStatus(302)->headers->get('Location');

    expect($location)->toStartWith('https://yak.example.com/deployments/auth-bounce?');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    expect($query['to'])->toBe('https://foo.yak.example.com/docs/api')
        ->and((int) $query['expires'])->toBe(now()->getTimestamp() + 600)
        ->and($deployment->fresh()->last_accessed_at->getTimestamp())->toBe(now()->subHour()->getTimestamp());

    $this->get($location)->assertRedirectContains('https://foo.yak.example.com/_yak/auth?ticket=');
});

it('accepts a preview cookie up to its last second', function () {
    $this->mock(DeploymentContainerManager::class)->shouldReceive('resolveContainerIp')->andReturn('10.0.0.5');
    $deployment = BranchDeployment::factory()->running()->create(['hostname' => 'foo.yak.example.com', 'preview_manifest' => ['port' => 8080]]);
    $cookie = previewCookie('foo.yak.example.com');

    $this->travel(PreviewAccess::COOKIE_TTL_SECONDS)->seconds();

    wakePreview('FOO.yak.example.com', $cookie)
        ->assertOk()
        ->assertHeader('X-Upstream-Host', '10.0.0.5')
        ->assertHeader('X-Upstream-Port', '8080')
        ->assertHeader('X-Yak-Deployment-Id', (string) $deployment->id);
    expect($deployment->fresh()->last_accessed_at->getTimestamp())->toBe(now()->getTimestamp());

    $this->travel(1)->seconds();

    wakePreview(cookie: $cookie)->assertRedirectContains('/deployments/auth-bounce')->assertHeaderMissing('X-Upstream-Host');
});

it('bounces a preview cookie that does not fit', function (Closure $cookie) {
    BranchDeployment::factory()->running()->create(['hostname' => 'foo.yak.example.com']);

    wakePreview(cookie: $cookie())->assertRedirectContains('/deployments/auth-bounce')->assertHeaderMissing('X-Upstream-Host');
})->with([
    'another host' => [function () {
        BranchDeployment::factory()->running()->create(['hostname' => 'bar.yak.example.com']);

        return previewCookie('bar.yak.example.com');
    }],
    'tampered' => [fn () => 'tampered.value'],
]);

it('answers 404 for an unknown host', function () {
    wakePreview('unknown.yak.example.com')
        ->assertNotFound()
        ->assertSee('No preview here')
        ->assertSee('unknown.yak.example.com');
});

it('shows the waking page and queues the wake of a sleeping preview', function () {
    Queue::fake();
    $deployment = BranchDeployment::factory()->hibernated()->create([
        'hostname' => 'foo.yak.example.com',
        'branch_name' => 'update-contact-page-design',
        'preview_manifest' => ['port' => 3000],
    ]);

    wakePreview(cookie: previewCookie('foo.yak.example.com'))
        ->assertStatus(425)
        ->assertHeaderMissing('X-Upstream-Host')
        ->assertSee('Waking up the preview')
        ->assertSee('class="hostchip" title="foo.yak.example.com"', false)
        ->assertSee($deployment->repository->name)
        ->assertSee('update-contact-page-design')
        ->assertSee('<noscript><meta http-equiv="refresh"', false)
        ->assertSee('data-testid="elapsed"', false);

    Queue::assertPushed(WakeHibernatedDeploymentJob::class, 1);
    expect($deployment->fresh()->status->value)->toBe('starting');
});

it('shows the failure page for a failed preview', function () {
    BranchDeployment::factory()->failed('the sandbox ran out of disk')->create(['hostname' => 'foo.yak.example.com', 'preview_manifest' => ['port' => 3000]]);

    wakePreview(cookie: previewCookie('foo.yak.example.com'))
        ->assertStatus(502)
        ->assertSee('Preview unavailable')
        ->assertSee('the sandbox ran out of disk');
});

it('routes each preview host to the port of its app', function (?array $apps, string $host, ?string $port) {
    $this->mock(DeploymentContainerManager::class)->shouldReceive('resolveContainerIp')->andReturn('10.0.0.5');
    BranchDeployment::factory()->running()->create([
        'hostname' => 'foo.yak.example.com',
        'preview_manifest' => ['port' => 3000, ...($apps === null ? [] : ['apps' => $apps])],
    ]);

    $response = wakePreview($host, previewCookie($host));

    if ($port === null) {
        $response->assertNotFound()->assertHeaderMissing('X-Upstream-Port');
    } else {
        $response->assertOk()->assertHeader('X-Upstream-Port', $port);
    }
})->with(function () {
    $apps = [['name' => 'web', 'default' => true, 'port' => 4000], ['name' => 'api', 'port' => 5173], ['name' => 'docs']];

    return [
        'base host, default app' => [$apps, 'foo.yak.example.com', '4000'],
        'app with a port' => [$apps, 'foo--api.yak.example.com', '5173'],
        'app without a port' => [$apps, 'foo--docs.yak.example.com', '3000'],
        'undeclared app' => [$apps, 'foo--nope.yak.example.com', null],
        'name of the default app' => [$apps, 'foo--web.yak.example.com', null],
        'no apps, base host' => [null, 'foo.yak.example.com', '3000'],
        'no apps, app host' => [null, 'foo--api.yak.example.com', null],
        'no apps, default host' => [null, 'foo--default.yak.example.com', null],
    ];
});
