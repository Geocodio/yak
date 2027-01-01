<?php

use App\Models\BranchDeployment;
use App\Models\User;
use App\Services\PreviewAccess;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Tests\Support\VisibilityWorld;

beforeEach(function () {
    // The debug error page costs more than the rest of a refused request.
    config()->set('app.debug', false);
    config()->set('yak.deployments.hostname_suffix', 'yak.example.com');
});

function visitAuthBounce(string $to): TestResponse
{
    return test()->get(URL::temporarySignedRoute('deployments.auth-bounce', now()->addMinutes(10), ['to' => $to]));
}

it('sends a signed-in person to the preview with a ticket', function () {
    BranchDeployment::factory()->running()->create(['hostname' => 'foo.yak.example.com']);
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = visitAuthBounce('https://Foo.Yak.Example.Com/path?x=1');

    $response->assertRedirectContains('https://foo.yak.example.com/_yak/auth?ticket=');
    parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);
    expect($query['to'])->toBe('/path?x=1')
        ->and(app(PreviewAccess::class)->redeemTicket('foo.yak.example.com', $query['ticket']))->toBe($user->id);
});

it('expires the old domain-wide cookies', function (string $sessionCookie, array $expired) {
    config()->set('session.cookie', $sessionCookie);

    $cookies = collect(visitAuthBounce('https://foo.yak.example.com/path')->headers->getCookies())
        ->filter(fn ($cookie) => $cookie->getDomain() === 'yak.example.com');

    expect($cookies->map->getName()->sort()->values()->all())->toBe($expired);
    foreach ($cookies as $cookie) {
        expect($cookie->getExpiresTime())->toBeLessThan(now()->getTimestamp());
    }
})->with([
    'own name' => ['acme-session', ['XSRF-TOKEN', 'acme-session', 'yak-session']],
    'host prefix' => ['__Host-yak-session', ['XSRF-TOKEN', 'yak-session']],
]);

it('remembers the preview for a guest and sends them to login', function () {
    visitAuthBounce('https://foo.yak.example.com/path')->assertRedirect(route('login'));

    expect(session('url.intended'))->toBe('https://foo.yak.example.com/path');
});

it('refuses a link that is not validly signed', function () {
    $this->get('/deployments/auth-bounce?to=' . urlencode('https://foo.yak.example.com/path'))->assertForbidden();
    $this->get(URL::temporarySignedRoute('deployments.auth-bounce', now()->subSecond(), ['to' => 'https://foo.yak.example.com/path']))
        ->assertForbidden();
});

it('refuses a target that is not a preview', function (string $to, string $suffix = 'yak.example.com') {
    config()->set('yak.deployments.hostname_suffix', $suffix);

    visitAuthBounce($to)->assertStatus(400);

    expect(session('url.intended'))->toBeNull();
})->with([
    'plain http' => ['http://foo.yak.example.com/path'],
    'foreign host' => ['https://evil.example.net/foo'],
    'lookalike suffix' => ['https://evilyak.example.com/foo'],
    'the dashboard itself' => ['https://yak.example.com/tasks'],
    'nothing' => [''],
    'preview name before the at sign' => ['https://foo.yak.example.com@evil.example.net/path'],
    'no scheme' => ['//foo.yak.example.com/path'],
    'previews not configured' => ['https://foo.yak.example.com/path', ''],
]);

it('answers 404 for a host with nothing behind it', function () {
    $this->actingAs(User::factory()->create());

    visitAuthBounce('https://ghost.yak.example.com/path')->assertNotFound()->assertHeaderMissing('Location');
});

it('answers a stranger to a private preview like an unknown host', function (string $stranger) {
    config()->set('yak.deployments.hostname_suffix', 'test');
    $world = VisibilityWorld::build();
    $host = VisibilityWorld::HOSTNAME;

    $this->actingAs($world->{$stranger});
    $hidden = visitAuthBounce("https://{$host}/")->assertNotFound();
    $missing = visitAuthBounce('https://ghost.test/')->assertNotFound();
    expect(str_replace($host, 'HOST', withoutPageAddress($hidden->getContent())))
        ->toBe(str_replace('ghost.test', 'HOST', withoutPageAddress($missing->getContent())));

    $this->actingAs($world->owner);
    visitAuthBounce("https://{$host}/")->assertRedirectContains("https://{$host}/_yak/auth?ticket=");
})->with(['other', 'admin']);
