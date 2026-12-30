<?php

use App\Models\BranchDeployment;
use App\Models\User;
use App\Services\DeploymentContainerManager;
use App\Services\PreviewAccess;
use Illuminate\Testing\TestResponse;

function exchangePreviewTicket(string $host, string $ticket, string $to = '/page'): TestResponse
{
    return test()->withHeaders(['X-Forwarded-Host' => $host])
        ->get('/internal/deployments/preview-auth?' . http_build_query(['ticket' => $ticket, 'to' => $to]));
}

function mintPreviewTicket(string $host = 'foo.yak.example.com'): string
{
    BranchDeployment::factory()->running()->create(['hostname' => $host, 'preview_manifest' => ['port' => 3000]]);

    return app(PreviewAccess::class)->mintTicket($host, User::factory()->create());
}

it('trades a ticket once for a host-only cookie that wakes the preview', function () {
    $this->mock(DeploymentContainerManager::class)->shouldReceive('resolveContainerIp')->andReturn('10.0.0.5');
    $ticket = mintPreviewTicket();

    $response = exchangePreviewTicket('Foo.yak.example.com', $ticket, '/page?x=1');

    $response->assertStatus(302)->assertHeader('Location', '/page?x=1');
    $cookie = $response->headers->getCookies()[0];
    expect([$cookie->getName(), $cookie->getPath(), $cookie->getDomain(), $cookie->isSecure(), $cookie->isHttpOnly(), $cookie->getSameSite()])
        ->toBe(['__Host-yak_preview', '/', null, true, true, 'lax']);
    // The test response counts Max-Age from the real clock, so a second may have passed.
    expect($cookie->getMaxAge())->toBeBetween(28790, 28800);

    exchangePreviewTicket('foo.yak.example.com', $ticket)
        ->assertStatus(401)
        ->assertSee('This preview link has expired. Reload the page to sign in again.')
        ->assertCookieMissing(PreviewAccess::COOKIE_NAME);

    $this->withUnencryptedCookie(PreviewAccess::COOKIE_NAME, $cookie->getValue())
        ->get('/internal/deployments/wake', ['X-Forwarded-Host' => 'foo.yak.example.com'])
        ->assertOk()
        ->assertHeader('X-Upstream-Host', '10.0.0.5');
});

it('honours a ticket for one minute', function (int $seconds, int $status) {
    $ticket = mintPreviewTicket();

    $this->travel($seconds)->seconds();

    exchangePreviewTicket('foo.yak.example.com', $ticket)->assertStatus($status);
})->with([[60, 302], [61, 401]]);

it('refuses a ticket that does not fit', function (Closure $exchange) {
    $exchange(mintPreviewTicket())->assertStatus(401)->assertCookieMissing(PreviewAccess::COOKIE_NAME);
})->with([
    'another host' => [function (string $ticket) {
        BranchDeployment::factory()->running()->create(['hostname' => 'bar.yak.example.com']);

        return exchangePreviewTicket('bar.yak.example.com', $ticket);
    }],
    'unknown host' => [fn (string $ticket) => exchangePreviewTicket('ghost.yak.example.com', $ticket)],
    'changed signature' => [fn (string $ticket) => exchangePreviewTicket('foo.yak.example.com', $ticket . 'a')],
    'garbage' => [fn (string $ticket) => exchangePreviewTicket('foo.yak.example.com', 'garbage')],
    'a cookie value' => [fn (string $ticket) => exchangePreviewTicket('foo.yak.example.com', previewCookie('foo.yak.example.com'))],
]);

it('never redirects off the preview host', function () {
    exchangePreviewTicket('foo.yak.example.com', mintPreviewTicket(), '//evil.example.net')
        ->assertStatus(302)
        ->assertHeader('Location', '/');
});

it('keeps the dashboard session cookie on its own host', function () {
    expect(config('session.domain'))->toBeNull()
        ->and(file_get_contents(base_path('ansible/roles/yak-container/templates/env.j2')))->not->toMatch('/^SESSION_DOMAIN=\./m');
});
