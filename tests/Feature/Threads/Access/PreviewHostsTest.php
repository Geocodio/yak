<?php

use App\Models\BranchDeployment;
use App\Models\Repository;
use App\Models\ThreadShare;
use App\Services\BranchDeploymentProvisioner;
use App\Services\DeploymentShareTokens;
use App\Services\DeploymentWaker;
use App\Services\PreviewAccess;
use App\Services\Threads\Preview\ThreadPreviewHosts;
use Tests\Support\VisibilityRoutes;
use Tests\Support\VisibilityWorld;

const ACCESS_UNKNOWN_HOST = 'missing-preview.test';

beforeEach(function (): void {
    config(['yak.deployments.internal.ingress_ip_cidr' => '0.0.0.0/0']);
    $this->mock(DeploymentWaker::class)->shouldReceive('ensureReady')->andReturn(['state' => 'ready', 'host' => '10.0.0.1', 'port' => 3000]);
    $this->world = VisibilityWorld::build();
});

/** A body with the host name masked, so a hidden host and an unknown host compare equal. */
function accessHostMasked($response, string $host): string
{
    return str_replace($host, 'HOST', (string) $response->getContent());
}

function accessWakeAs($test, string $host, int $userId)
{
    return $test->withUnencryptedCookie(PreviewAccess::COOKIE_NAME, previewCookie($host, $userId))
        ->get('/internal/deployments/wake', ['X-Forwarded-Host' => $host, 'X-Forwarded-Uri' => '/']);
}

function accessWakeAnonymously($test, string $host, string $uri = '/', array $cookies = [])
{
    foreach ($cookies as $name => $value) {
        $test = $test->withCookie($name, $value);
    }

    return $test->get('/internal/deployments/wake', ['X-Forwarded-Host' => $host, 'X-Forwarded-Uri' => $uri]);
}

it('answers every preview host route for a hidden preview exactly like an unknown host', function (string $stranger): void {
    config(['yak.deployments.hostname_suffix' => 'yak.example.com']);
    $threadHost = app(ThreadPreviewHosts::class)->hostnameFor($this->world->thread);
    $user = $this->world->{$stranger};
    $access = app(PreviewAccess::class);
    $requests = [
        'deployments.preview-auth' => fn (string $host) => $this->withHeaders(['X-Forwarded-Host' => $host])
            ->get('/internal/deployments/preview-auth?' . http_build_query(['ticket' => $access->mintTicket($host, $user), 'to' => '/'])),
        'deployments.status' => fn (string $host) => $this->actingAs($user)->get('/internal/deployments/status?host=' . $host),
        'deployments.wake' => fn (string $host) => accessWakeAs($this, $host, $user->id),
        'threads.preview.wake' => fn (string $host) => $this->withHeaders(['X-Forwarded-Host' => $host, 'X-Forwarded-Uri' => '/'])
            ->withUnencryptedCookie(PreviewAccess::COOKIE_NAME, previewCookie($host, $user->id))->get('/internal/threads/preview/wake'),
        'threads.preview.host-status' => fn (string $host) => $this->withHeaders(['X-Forwarded-Host' => $host])
            ->withUnencryptedCookie(PreviewAccess::COOKIE_NAME, previewCookie($host, $user->id))->get('/internal/threads/preview/status'),
    ];
    $statuses = ['deployments.preview-auth' => 401, 'deployments.status' => 404, 'deployments.wake' => 404];

    foreach (VisibilityRoutes::hosts() as $name) {
        expect($requests)->toHaveKey($name);
        [$hiddenHost, $missingHost] = str_starts_with($name, 'threads.')
            ? [$threadHost, 't-nope000000.yak.example.com']
            : [VisibilityWorld::HOSTNAME, ACCESS_UNKNOWN_HOST];

        $hidden = $requests[$name]($hiddenHost);
        $missing = $requests[$name]($missingHost);

        expect($hidden->getStatusCode())->toBe($missing->getStatusCode(), $name)
            ->and($hidden->getStatusCode())->toBe($statuses[$name] ?? $missing->getStatusCode(), $name)
            ->and(accessHostMasked($hidden, $hiddenHost))->toBe(accessHostMasked($missing, $missingHost), $name)
            ->and($hidden->headers->has('X-Upstream-Host'))->toBeFalse($name)
            ->and(implode(';', $hidden->headers->all('set-cookie')))->not->toContain(PreviewAccess::COOKIE_NAME);
    }

    $this->actingAs($user)->get('/deployments?status=all')
        ->assertOk()
        ->assertDontSee(VisibilityWorld::HOSTNAME)
        ->assertDontSee(VisibilityWorld::BRANCH);
})->with(['other', 'admin']);

it('lets the owner and a shared person into the preview until the share is revoked', function (): void {
    $share = ThreadShare::factory()->create(['thread_id' => $this->world->thread->id, 'user_id' => $this->world->other->id]);
    $access = app(PreviewAccess::class);

    foreach ([$this->world->owner, $this->world->other] as $user) {
        accessWakeAs($this, VisibilityWorld::HOSTNAME, $user->id)->assertOk()->assertHeader('X-Upstream-Host', '10.0.0.1');
        $this->actingAs($user)->get('/internal/deployments/status?host=' . VisibilityWorld::HOSTNAME)->assertOk();
        expect($access->redeemTicket(VisibilityWorld::HOSTNAME, $access->mintTicket(VisibilityWorld::HOSTNAME, $user)))->toBe($user->id);
    }

    $share->delete();

    $revoked = accessWakeAs($this, VisibilityWorld::HOSTNAME, $this->world->other->id);
    $missing = accessWakeAs($this, ACCESS_UNKNOWN_HOST, $this->world->other->id);

    expect($revoked->getStatusCode())->toBe(404)
        ->and(accessHostMasked($revoked, VisibilityWorld::HOSTNAME))->toBe(accessHostMasked($missing, ACCESS_UNKNOWN_HOST));
});

it('decides entry per host and user', function (): void {
    $access = app(PreviewAccess::class);

    expect($access->mayEnter(VisibilityWorld::HOSTNAME, $this->world->owner->id))->toBeTrue()
        ->and($access->mayEnter(strtoupper(VisibilityWorld::HOSTNAME), $this->world->owner->id))->toBeTrue()
        ->and($access->mayEnter(VisibilityWorld::HOSTNAME, $this->world->other->id))->toBeFalse()
        ->and($access->mayEnter(VisibilityWorld::HOSTNAME, $this->world->admin->id))->toBeFalse()
        ->and($access->mayEnter(VisibilityWorld::HOSTNAME, $this->world->missingId))->toBeFalse()
        ->and($access->mayEnter(ACCESS_UNKNOWN_HOST, $this->world->other->id))->toBeTrue();
});

it('answers an upper-case forwarded host like the lower-case one', function (): void {
    $lowerStranger = accessWakeAs($this, VisibilityWorld::HOSTNAME, $this->world->other->id);

    foreach ([strtoupper(VisibilityWorld::HOSTNAME), ucfirst(VisibilityWorld::HOSTNAME)] as $host) {
        $stranger = accessWakeAs($this, $host, $this->world->other->id);
        expect($stranger->getStatusCode())->toBe(404)
            ->and(accessHostMasked($stranger, strtolower($host)))->toBe(accessHostMasked($lowerStranger, VisibilityWorld::HOSTNAME));

        accessWakeAs($this, $host, $this->world->owner->id)->assertOk()->assertHeader('X-Upstream-Host', '10.0.0.1');
    }
});

it('sends a visitor without a preview cookie through the auth bounce', function (): void {
    $response = accessWakeAnonymously($this, VisibilityWorld::HOSTNAME)->assertStatus(302);

    expect($response->headers->get('Location'))->toContain(route('deployments.auth-bounce', absolute: false));
});

it('keeps a thread shared to one person private for share tokens', function (): void {
    ThreadShare::factory()->create(['thread_id' => $this->world->thread->id, 'user_id' => $this->world->other->id]);
    $tokens = app(DeploymentShareTokens::class);
    $deployment = $this->world->deployment;
    $token = $tokens->mint($deployment, expiresInDays: 7);
    $deployment->refresh();

    $byToken = accessWakeAnonymously($this, VisibilityWorld::HOSTNAME, "/_share/{$token}/x");
    $byCookie = accessWakeAnonymously($this, VisibilityWorld::HOSTNAME, '/x', ['yak_share_session' => $tokens->cookieValue($deployment)]);
    $missing = accessWakeAnonymously($this, ACCESS_UNKNOWN_HOST, '/x');

    expect($byToken->getStatusCode())->toBe(404)
        ->and(accessHostMasked($byToken, VisibilityWorld::HOSTNAME))->toBe(accessHostMasked($missing, ACCESS_UNKNOWN_HOST))
        ->and($byCookie->getStatusCode())->toBe(302);

    accessWakeAs($this, VisibilityWorld::HOSTNAME, $this->world->other->id)->assertOk();
});

it('keeps an installer-created preview host private to the thread owner', function (): void {
    BranchDeployment::withoutGlobalScopes()->delete();
    $deployment = app(BranchDeploymentProvisioner::class)->provision(
        Repository::where('slug', VisibilityWorld::REPO)->firstOrFail(),
        VisibilityWorld::BRANCH,
    );
    $deployment->update(['hostname' => 'webhook-preview.test']);
    $access = app(PreviewAccess::class);

    expect($deployment->yak_task_id)->toBe($this->world->task->id)
        ->and($access->mayEnter('webhook-preview.test', $this->world->owner->id))->toBeTrue();

    foreach (['other', 'admin'] as $stranger) {
        $id = $this->world->{$stranger}->id;
        $hidden = accessWakeAs($this, 'webhook-preview.test', $id);
        $missing = accessWakeAs($this, ACCESS_UNKNOWN_HOST, $id);

        expect($access->mayEnter('webhook-preview.test', $id))->toBeFalse()
            ->and($hidden->getStatusCode())->toBe(404)
            ->and(accessHostMasked($hidden, 'webhook-preview.test'))->toBe(accessHostMasked($missing, ACCESS_UNKNOWN_HOST));
    }
});
