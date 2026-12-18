<?php

use App\DataTransferObjects\PreviewManifest;
use App\DataTransferObjects\PreviewWakeOutcome;
use App\Models\Repository;
use App\Models\Thread;
use App\Services\PreviewAccess;
use App\Services\Threads\Preview\ThreadPreviewActivity;
use App\Services\Threads\Preview\ThreadPreviewHosts;
use App\Services\Threads\Preview\ThreadPreviewWaker;
use App\Support\PreviewHost;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\VisibilityWorld;

beforeEach(function () {
    config(['yak.deployments.hostname_suffix' => 'yak.example.com', 'yak.deployments.internal.ingress_ip_cidr' => '0.0.0.0/0', 'app.url' => 'https://yak.example.com']);
    $this->world = VisibilityWorld::build();
    $this->thread = $this->world->thread;
    $this->host = app(ThreadPreviewHosts::class)->hostnameFor($this->thread);
});

function wakeRequest($test, string $host, ?string $cookie = null, array $headers = [])
{
    $request = $test->withHeaders(['X-Forwarded-Host' => $host, 'X-Forwarded-Uri' => '/docs', ...$headers]);

    return ($cookie === null ? $request : $request->withUnencryptedCookie(PreviewAccess::COOKIE_NAME, $cookie))->get('/internal/threads/preview/wake');
}

it('redirects to the bounce when there is no cookie', function () {
    wakeRequest($this, $this->host)
        ->assertRedirectContains('https://yak.example.com/deployments/auth-bounce')
        ->assertRedirectContains('to=' . urlencode("https://{$this->host}/docs"));
});

it('answers ready with upstream headers that replace client sent ones', function () {
    $this->mock(ThreadPreviewWaker::class)->shouldReceive('requestWake')->andReturn(PreviewWakeOutcome::ready('10.0.0.7', 3000));
    $cookie = previewCookie($this->host, $this->world->owner->id);

    wakeRequest($this, $this->host, $cookie, ['X-Upstream-Host' => 'evil.test', 'X-Upstream-Port' => '22'])
        ->assertOk()
        ->assertHeader('X-Upstream-Host', '10.0.0.7')
        ->assertHeader('X-Upstream-Port', '3000')
        ->assertHeader('X-Yak-Thread-Id', (string) $this->thread->id);
});

it('reads the raw preview cookie the browser sends, which the cookie middleware must not decrypt', function () {
    $this->mock(ThreadPreviewWaker::class)->shouldReceive('requestWake')->andReturn(PreviewWakeOutcome::ready('10.0.0.7', 3000));
    $cookie = previewCookie($this->host, $this->world->owner->id);

    $this->withHeaders(['X-Forwarded-Host' => $this->host, 'X-Forwarded-Uri' => '/'])
        ->withUnencryptedCookie(PreviewAccess::COOKIE_NAME, $cookie)
        ->get('/internal/threads/preview/wake')
        ->assertOk();
});

it('records activity on every request', function () {
    $this->mock(ThreadPreviewWaker::class)->shouldReceive('requestWake')->andReturn(PreviewWakeOutcome::ready('10.0.0.7', 3000));

    wakeRequest($this, $this->host, previewCookie($this->host, $this->world->owner->id))->assertOk();

    expect(Thread::withoutGlobalScopes()->find($this->thread->id)->preview_last_request_at)->not->toBeNull();
});

it('answers 425 with the polling page while waking', function () {
    $this->mock(ThreadPreviewWaker::class)->shouldReceive('requestWake')->andReturn(PreviewWakeOutcome::waking(['Waking the sandbox']));

    wakeRequest($this, $this->host, previewCookie($this->host, $this->world->owner->id))
        ->assertStatus(425)
        ->assertSee('Waking the sandbox');
});

it('answers 502 with the failed page when the dev server fails', function () {
    $this->mock(ThreadPreviewWaker::class)->shouldReceive('requestWake')->andReturn(PreviewWakeOutcome::failing('port 3000 is closed'));

    wakeRequest($this, $this->host, previewCookie($this->host, $this->world->owner->id))
        ->assertStatus(502)
        ->assertSee('port 3000 is closed');
});

it('answers a hidden thread like an unknown host', function (string $stranger) {
    $unknown = 't-nope000000.yak.example.com';
    $user = $this->world->{$stranger};

    $hidden = wakeRequest($this, $this->host, previewCookie($this->host, $user->id));
    $missing = wakeRequest($this, $unknown, previewCookie($unknown, $user->id));

    expect($hidden->getStatusCode())->toBe(404)->and($missing->getStatusCode())->toBe(404)
        ->and($hidden->getContent())->toBe($missing->getContent());
})->with(['other', 'admin']);

it('sends today\'s headers when the setting is off', function () {
    $this->mock(ThreadPreviewWaker::class)->shouldReceive('requestWake')->andReturn(PreviewWakeOutcome::ready('10.0.0.7', 3000));
    config(['yak.threads.app_notes' => false]);
    Repository::query()->update(['preview_notes_policy_rewrite_enabled' => true]);
    DB::enableQueryLog();

    $response = wakeRequest($this, $this->host, previewCookie($this->host, $this->world->owner->id))->assertOk();

    $custom = collect($response->headers->keys())->filter(fn (string $name): bool => str_starts_with($name, 'x-upstream-') || str_starts_with($name, 'x-yak-'))->sort()->values()->all();

    expect($custom)->toBe(['x-upstream-host', 'x-upstream-port', 'x-yak-thread-id'])
        ->and(collect(DB::getQueryLog())->contains(fn (array $query): bool => str_contains($query['query'], 'from "repositories"')))->toBeFalse();
});

it('answers the policy header only when both settings are on', function () {
    config(['yak.threads.app_notes' => true]);
    $this->mock(ThreadPreviewWaker::class)->shouldReceive('requestWake')->andReturn(
        PreviewWakeOutcome::ready('10.0.0.7', 3000),
        PreviewWakeOutcome::ready('10.0.0.7', 3000),
        PreviewWakeOutcome::waking(['Waking']),
        PreviewWakeOutcome::failing('closed'),
    );
    $cookie = previewCookie($this->host, $this->world->owner->id);
    $repository = Repository::query()->where('slug', $this->thread->repo)->firstOrFail();

    wakeRequest($this, $this->host, $cookie)->assertOk()->assertHeaderMissing('X-Yak-App-Notes-Policy');

    $repository->update(['preview_notes_policy_rewrite_enabled' => true]);
    wakeRequest($this, $this->host, $cookie)->assertOk()->assertHeader('X-Yak-App-Notes-Policy', 'rewrite');

    wakeRequest($this, $this->host, $cookie)->assertStatus(425)->assertHeaderMissing('X-Yak-App-Notes-Policy');

    wakeRequest($this, $this->host, $cookie)->assertStatus(502)->assertHeaderMissing('X-Yak-App-Notes-Policy');
});

it('routes an app host to the port the waker finds for that app', function () {
    $waker = $this->mock(ThreadPreviewWaker::class);
    $waker->shouldReceive('requestWake')->andReturn(PreviewWakeOutcome::ready('10.0.0.7', 3000));
    $waker->shouldReceive('isAppDeclared')->andReturn(null);
    $waker->shouldReceive('portForApp')->with(Mockery::any(), 'api')->andReturn(5173);
    $appHost = PreviewHost::appHostname($this->host, 'api');

    wakeRequest($this, $appHost, previewCookie($appHost, $this->world->owner->id))
        ->assertOk()
        ->assertHeader('X-Upstream-Host', '10.0.0.7')
        ->assertHeader('X-Upstream-Port', '5173');
});

it('answers an undeclared app like an unknown host', function () {
    $waker = $this->mock(ThreadPreviewWaker::class);
    $waker->shouldReceive('requestWake')->andReturn(PreviewWakeOutcome::ready('10.0.0.7', 3000));
    $waker->shouldReceive('isAppDeclared')->andReturn(null);
    $waker->shouldReceive('portForApp')->with(Mockery::any(), 'nope')->andReturn(null);
    $appHost = PreviewHost::appHostname($this->host, 'nope');

    wakeRequest($this, $appHost, previewCookie($appHost, $this->world->owner->id))
        ->assertNotFound()
        ->assertHeaderMissing('X-Upstream-Port');
});

it('keeps the manifest port for the base host without asking for an app port', function () {
    $waker = $this->mock(ThreadPreviewWaker::class);
    $waker->shouldReceive('requestWake')->andReturn(PreviewWakeOutcome::ready('10.0.0.7', 3000));
    $waker->shouldNotReceive('portForApp');

    wakeRequest($this, $this->host, previewCookie($this->host, $this->world->owner->id))
        ->assertOk()
        ->assertHeader('X-Upstream-Port', '3000');
});

it('finds app ports from the cached manifest', function () {
    $manifest = PreviewManifest::fromArray(['port' => 3000, 'health_probe_path' => '/', 'apps' => [
        ['name' => 'web', 'default' => true],
        ['name' => 'api', 'port' => 5173],
        ['name' => 'docs'],
    ]]);
    Cache::put("thread-preview:manifest:{$this->thread->id}", ['port' => 3000, 'coldStart' => '', 'manifest' => $manifest->toArray()], 600);
    $waker = app(ThreadPreviewWaker::class);

    expect($waker->portForApp($this->thread, 'api'))->toBe(5173)
        ->and($waker->portForApp($this->thread, 'docs'))->toBe(3000)
        ->and($waker->portForApp($this->thread, 'web'))->toBeNull()
        ->and($waker->portForApp($this->thread, 'nope'))->toBeNull();
});

it('answers an undeclared app 404 without waking when the manifest is cached', function () {
    $manifest = PreviewManifest::fromArray(['port' => 3000, 'health_probe_path' => '/', 'apps' => [['name' => 'web', 'default' => true]]]);
    Cache::put("thread-preview:manifest:{$this->thread->id}", ['port' => 3000, 'coldStart' => '', 'manifest' => $manifest->toArray()], 600);
    $this->spy(ThreadPreviewActivity::class);
    $appHost = PreviewHost::appHostname($this->host, 'nope');

    wakeRequest($this, $appHost, previewCookie($appHost, $this->world->owner->id))->assertNotFound();
    expect(Thread::withoutGlobalScopes()->find($this->thread->id)->preview_last_request_at)->toBeNull();
    $this->app->make(ThreadPreviewActivity::class)->shouldNotHaveReceived('record');
});

it('sends the base host to the port of an app that is the default', function () {
    $manifest = PreviewManifest::fromArray(['port' => 80, 'health_probe_path' => '/', 'apps' => [['name' => 'web', 'default' => true, 'port' => 3000], ['name' => 'api']]]);

    expect($manifest->defaultPort())->toBe(3000)
        ->and(PreviewManifest::fromArray(['port' => 80, 'health_probe_path' => '/'])->defaultPort())->toBe(80);
});

it('answers a --default host like an unknown host when the manifest declares no apps', function () {
    Cache::put("thread-preview:manifest:{$this->thread->id}", ['port' => 3000, 'coldStart' => '', 'manifest' => PreviewManifest::fromArray(['port' => 3000, 'health_probe_path' => '/'])->toArray()], 600);
    $appHost = PreviewHost::appHostname($this->host, 'default');

    wakeRequest($this, $appHost, previewCookie($appHost, $this->world->owner->id))->assertNotFound()->assertHeaderMissing('X-Upstream-Port');
});

it('answers a host named after the default app like an unknown host', function () {
    $manifest = PreviewManifest::fromArray(['port' => 3000, 'health_probe_path' => '/', 'apps' => [['name' => 'web', 'default' => true], ['name' => 'api']]]);
    Cache::put("thread-preview:manifest:{$this->thread->id}", ['port' => 3000, 'coldStart' => '', 'manifest' => $manifest->toArray()], 600);
    $appHost = PreviewHost::appHostname($this->host, 'web');

    wakeRequest($this, $appHost, previewCookie($appHost, $this->world->owner->id))->assertNotFound()->assertHeaderMissing('X-Upstream-Port');
});

it('answers an Inertia visit to the preview like any other request, not with an Inertia reload of the wake path', function () {
    $this->mock(ThreadPreviewWaker::class)->shouldReceive('requestWake')->andReturn(PreviewWakeOutcome::ready('10.0.0.7', 3000));
    $cookie = previewCookie($this->host, $this->world->owner->id);

    wakeRequest($this, $this->host, $cookie, ['X-Inertia' => 'true', 'X-Inertia-Version' => 'an-app-under-preview'])
        ->assertOk()
        ->assertHeaderMissing('X-Inertia-Location')
        ->assertHeader('X-Upstream-Port', '3000');
});
