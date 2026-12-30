<?php

use App\DataTransferObjects\PreviewWakeOutcome;
use App\Models\Repository;
use App\Models\User;
use App\Services\PreviewAccess;
use App\Services\Threads\Preview\ThreadPreviewWaker;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

const WAKE_HOST = 't-wake000001.yak.example.com';

beforeEach(function () {
    config(['yak.deployments.hostname_suffix' => 'yak.example.com', 'yak.deployments.internal.ingress_ip_cidr' => '127.0.0.1/32']);
    $this->owner = User::factory()->create();
    $this->thread = previewSandboxThread(['owner_user_id' => $this->owner->id, 'preview_hostname' => WAKE_HOST, 'repo' => 'acme/widgets']);
});

/** A visit of the owner through the proxy. */
function previewVisit(string $host = WAKE_HOST, array $headers = []): TestResponse
{
    return test()->withHeaders(['X-Forwarded-Host' => $host, 'X-Forwarded-Uri' => '/', ...$headers])
        ->withUnencryptedCookie(PreviewAccess::COOKIE_NAME, previewCookie($host, test()->owner->id))
        ->get('/internal/threads/preview/wake');
}

/** The dev server answered a probe just now, so the real waker serves the visit. */
function previewAnsweredProbe(): void
{
    test()->thread->forceFill(['sandbox_ip' => '10.0.0.7'])->save();
    Cache::put('thread-preview:ready:' . test()->thread->id, ['port' => 3000, 'at' => now()->getTimestamp()], 600);
}

/** @param  list<array<string, mixed>>  $apps */
function cacheDeclaredApps(array $apps): void
{
    cachePreviewState(test()->thread, 'ready', manifest: ['port' => 3000, 'coldStart' => '', 'manifest' => ['port' => 3000, 'apps' => $apps]]);
}

it('answers ready with its own upstream headers, never those a client sent, and records the visit', function () {
    previewAnsweredProbe();

    $response = previewVisit(headers: ['X-Upstream-Host' => 'evil.test', 'X-Upstream-Port' => '22', 'X-Inertia' => 'true', 'X-Inertia-Version' => 'an-app-under-preview'])
        ->assertOk()
        ->assertHeader('X-Upstream-Host', '10.0.0.7')
        ->assertHeader('X-Upstream-Port', '3000')
        ->assertHeader('X-Yak-Thread-Id', (string) $this->thread->id)
        ->assertHeaderMissing('X-Inertia-Location')
        ->assertHeaderMissing('X-Frame-Options')
        ->assertHeaderMissing('Content-Security-Policy')
        ->assertHeaderMissing('X-Yak-App-Notes-Policy');

    expect($this->thread->fresh()->preview_last_request_at->equalTo(now()))->toBeTrue()
        ->and($response->getContent())->toBe('');
});

it('answers each other outcome with its status and page, and without an upstream', function (PreviewWakeOutcome $outcome, int $status, string $text) {
    $this->mock(ThreadPreviewWaker::class)->shouldReceive('requestWake')->andReturn($outcome);

    previewVisit()->assertStatus($status)->assertSee($text)->assertHeaderMissing('X-Upstream-Host')->assertHeaderMissing('X-Yak-App-Notes-Policy');
})->with([
    'waking' => [fn () => PreviewWakeOutcome::waking(['Waking the sandbox']), 425, 'Waking the sandbox'],
    'no free place' => [fn () => PreviewWakeOutcome::waitingForSlot(), 425, 'Waiting for a free sandbox'],
    'failing' => [fn () => PreviewWakeOutcome::failing('port 3000 is closed'), 502, 'port 3000 is closed'],
    'no manifest' => [fn () => PreviewWakeOutcome::noManifest(), 502, 'Open Yak dashboard'],
    'destroyed' => [fn () => PreviewWakeOutcome::destroyed(), 502, 'Open Yak dashboard'],
    'closed meanwhile' => [fn () => PreviewWakeOutcome::closed(), 404, 'No preview here'],
]);

it('asks the proxy to rewrite the script policy only when the install and the repository allow it', function (bool $install, bool $repository, ?string $header) {
    config(['yak.threads.app_notes' => $install]);
    Repository::factory()->create(['slug' => 'acme/widgets', 'preview_notes_policy_rewrite_enabled' => $repository]);
    previewAnsweredProbe();

    expect(previewVisit()->assertOk()->headers->get('X-Yak-App-Notes-Policy'))->toBe($header);
})->with([[true, true, 'rewrite'], [true, false, null], [false, true, null]]);

it('sends an app host to the port of that app', function (array $apps, string $label, string $port) {
    cacheDeclaredApps($apps);
    previewAnsweredProbe();

    previewVisit($label === '' ? WAKE_HOST : "t-wake000001--{$label}.yak.example.com")->assertOk()->assertHeader('X-Upstream-Port', $port);
})->with([
    'an app with its own port' => [[['name' => 'web', 'default' => true], ['name' => 'api', 'port' => 5173]], 'api', '5173'],
    'an app without a port' => [[['name' => 'web', 'default' => true], ['name' => 'docs']], 'docs', '3000'],
    'the base host' => [[['name' => 'web', 'default' => true], ['name' => 'api', 'port' => 5173]], '', '3000'],
]);

it('answers a host of an app that is not declared like an unknown host, without recording a visit', function (string $label, array $apps) {
    cacheDeclaredApps($apps);
    Queue::fake();

    previewVisit("t-wake000001--{$label}.yak.example.com")->assertNotFound()->assertHeaderMissing('X-Upstream-Port');

    expect($this->thread->fresh()->preview_last_request_at)->toBeNull();
    Queue::assertNothingPushed();
})->with([
    'an unknown name' => ['nope', [['name' => 'web', 'default' => true]]],
    'the name of the default app' => ['web', [['name' => 'web', 'default' => true], ['name' => 'api']]],
    'default without declared apps' => ['default', []],
]);

it('answers an undeclared app 404 once the sandbox tells which apps there are', function () {
    previewAnsweredProbe();
    Cache::forget("thread-preview:manifest:{$this->thread->id}");
    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\n");

    previewVisit('t-wake000001--nope.yak.example.com')->assertNotFound()->assertHeaderMissing('X-Upstream-Port');
});
