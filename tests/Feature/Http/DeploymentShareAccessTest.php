<?php

use App\Models\BranchDeployment;
use App\Services\DeploymentContainerManager;
use App\Services\DeploymentShareTokens;
use App\Services\PreviewAccess;
use Illuminate\Testing\TestResponse;
use Tests\Support\VisibilityWorld;

function visitSharedPreview(string $uri, ?string $cookie = null, string $host = 'share.yak.example.com'): TestResponse
{
    if ($cookie !== null) {
        test()->withCookie('yak_share_session', $cookie);
    }

    return test()->get('/internal/deployments/wake', ['X-Forwarded-Host' => $host, 'X-Forwarded-Uri' => $uri]);
}

/**
 * @return array{BranchDeployment, string}
 */
function sharedDeployment(string $host = 'share.yak.example.com'): array
{
    $deployment = BranchDeployment::factory()->running()->create(['hostname' => $host, 'preview_manifest' => ['port' => 80]]);
    $token = app(DeploymentShareTokens::class)->mint($deployment, expiresInDays: 7);

    return [$deployment, $token];
}

it('trades a share link for a share cookie that serves the preview', function () {
    $this->mock(DeploymentContainerManager::class)->shouldReceive('resolveContainerIp')->andReturn('10.0.0.1');
    [$deployment, $token] = sharedDeployment();
    $response = visitSharedPreview("/_share/{$token}/dashboard?tab=2")
        ->assertStatus(302)
        ->assertHeader('Location', '/dashboard?tab=2');
    $cookie = collect($response->headers->getCookies())->firstOrFail(fn ($cookie) => $cookie->getName() === 'yak_share_session');
    expect([$cookie->getPath(), $cookie->getDomain(), $cookie->isSecure(), $cookie->isHttpOnly(), $cookie->getSameSite()])
        ->toBe(['/', null, true, true, 'lax']);
    // The test response counts Max-Age from the real clock, so a second may have passed.
    expect($cookie->getMaxAge())->toBeBetween(604790, 604800);
    visitSharedPreview("/_share/{$token}")->assertStatus(302)->assertHeader('Location', '/');

    // The browser sends back exactly what it was given.
    $this->withUnencryptedCookie('yak_share_session', $cookie->getValue());
    visitSharedPreview('/users')->assertOk()->assertHeader('X-Upstream-Host', '10.0.0.1');
});

it('refuses a share link that does not fit', function () {
    [, $token] = sharedDeployment();
    [, $otherToken] = sharedDeployment('other.yak.example.com');

    foreach (['bogus', $otherToken] as $wrong) {
        visitSharedPreview("/_share/{$wrong}/dashboard")
            ->assertUnauthorized()
            ->assertSee("share link isn't valid", false)
            ->assertSee('share.yak.example.com')
            ->assertCookieMissing('yak_share_session');
    }

    // A preview cookie does not rescue a wrong link.
    $this->withUnencryptedCookie(PreviewAccess::COOKIE_NAME, previewCookie('share.yak.example.com'));
    visitSharedPreview('/_share/bogus/dashboard')->assertUnauthorized();

    $this->travel(7)->days();
    $this->travel(1)->seconds();

    visitSharedPreview("/_share/{$token}/dashboard")->assertUnauthorized();
});

it('stops honouring the share cookie when the link expires or is revoked', function () {
    $this->mock(DeploymentContainerManager::class)->shouldReceive('resolveContainerIp')->andReturn('10.0.0.1');
    [$deployment] = sharedDeployment();
    $cookie = app(DeploymentShareTokens::class)->cookieValue($deployment);

    $this->travel(7)->days();
    visitSharedPreview('/', $cookie)->assertOk();
    visitSharedPreview('/', 'forged')->assertRedirectContains('/deployments/auth-bounce');

    $this->travel(1)->seconds();
    visitSharedPreview('/', $cookie)->assertRedirectContains('/deployments/auth-bounce');

    $token = app(DeploymentShareTokens::class)->mint($deployment, expiresInDays: 7);
    $fresh = app(DeploymentShareTokens::class)->cookieValue($deployment);
    visitSharedPreview('/', $fresh)->assertOk();
    app(DeploymentShareTokens::class)->revoke($deployment);

    visitSharedPreview('/', $fresh)->assertRedirectContains('/deployments/auth-bounce');
    visitSharedPreview("/_share/{$token}/x")->assertUnauthorized();
});

it('refuses share credentials and strangers on a private thread', function () {
    $world = VisibilityWorld::build();
    $tokens = app(DeploymentShareTokens::class);
    $token = $tokens->mint($world->deployment, expiresInDays: 7);
    $host = VisibilityWorld::HOSTNAME;

    visitSharedPreview("/_share/{$token}/x", host: $host)->assertNotFound()->assertCookieMissing('yak_share_session');
    visitSharedPreview('/x', $tokens->cookieValue($world->deployment), $host)->assertRedirectContains('/deployments/auth-bounce');

    // A genuine preview cookie whose person lost the right to see the thread.
    preg_match('/=([^;]+);/', app(PreviewAccess::class)->setCookieHeader($host, $world->other->id), $cookie);
    $this->withUnencryptedCookie(PreviewAccess::COOKIE_NAME, $cookie[1]);
    visitSharedPreview('/x', host: $host)->assertNotFound()->assertSee('No preview here');
});

it('honours share links on a team thread', function () {
    $world = VisibilityWorld::forTeamControl();
    $token = app(DeploymentShareTokens::class)->mint($world->deployment, expiresInDays: 7);

    visitSharedPreview("/_share/{$token}/x", host: VisibilityWorld::HOSTNAME)->assertStatus(302)->assertHeader('Location', '/x');
});
