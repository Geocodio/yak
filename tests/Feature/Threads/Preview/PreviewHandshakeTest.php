<?php

use App\Enums\RepositoryPermission;
use App\Models\BranchDeployment;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\PreviewAccess;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;

const HANDSHAKE_HOST = 't-handshake1.yak.example.com';
const HANDSHAKE_UNKNOWN_HOST = 't-nope000000.yak.example.com';

beforeEach(function () {
    config(['yak.deployments.hostname_suffix' => 'yak.example.com', 'yak.deployments.internal.ingress_ip_cidr' => '127.0.0.1/32']);
    $this->owner = User::factory()->create();
    $this->thread = Thread::factory()->private($this->owner)->create(['preview_hostname' => HANDSHAKE_HOST]);
    $this->access = app(PreviewAccess::class);
});

/** The three steps a browser takes to get into a preview host: bounce, ticket exchange and the guarded request. */
function handshakeStep(string $step, string $host, User $user): TestResponse
{
    return match ($step) {
        'bounce' => test()->actingAs($user)->get(handshakeBounceUrl("https://{$host}/")),
        'exchange' => handshakeExchange($host, app(PreviewAccess::class)->mintTicket($host, $user)),
        'wake' => handshakeGuarded('/internal/threads/preview/wake', $host, previewCookie($host, $user->id)),
        'status' => handshakeGuarded('/internal/threads/preview/status', $host, previewCookie($host, $user->id)),
    };
}

function handshakeBounceUrl(string $to): string
{
    return URL::temporarySignedRoute('deployments.auth-bounce', now()->addMinutes(10), ['to' => $to]);
}

function handshakeExchange(string $host, string $ticket, string $to = '/'): TestResponse
{
    return test()->withHeaders(['X-Forwarded-Host' => $host])
        ->get('/internal/deployments/preview-auth?' . http_build_query(['ticket' => $ticket, 'to' => $to]));
}

function handshakeGuarded(string $path, string $host, ?string $cookie): TestResponse
{
    $request = test()->withHeaders(['X-Forwarded-Host' => $host, 'X-Forwarded-Uri' => '/docs?a=1']);

    return ($cookie === null ? $request : $request->withUnencryptedCookie(PreviewAccess::COOKIE_NAME, $cookie))->get($path);
}

function handshakeBody(TestResponse $response, string $host): string
{
    return str_replace($host, 'HOST', withoutPageAddress($response->getContent()));
}

it('answers a private preview to a stranger or an administrator exactly like an unknown host', function (string $step, int $status, bool $isAdmin) {
    $user = User::factory()->create();
    config(['claude-accounts.admin_user_ids' => $isAdmin ? [$user->id] : []]);

    $hidden = handshakeStep($step, HANDSHAKE_HOST, $user);
    $unknown = handshakeStep($step, HANDSHAKE_UNKNOWN_HOST, $user);

    expect($hidden->getStatusCode())->toBe($status)
        ->and($unknown->getStatusCode())->toBe($status)
        ->and(handshakeBody($hidden, HANDSHAKE_HOST))->toBe(handshakeBody($unknown, HANDSHAKE_UNKNOWN_HOST))
        ->and(implode(';', $hidden->headers->all('set-cookie')))->not->toContain(PreviewAccess::COOKIE_NAME)
        ->and($hidden->headers->has('X-Upstream-Host'))->toBeFalse();
})->with([['bounce', 404], ['exchange', 401], ['wake', 404], ['status', 404]])
    ->with(['stranger' => false, 'administrator' => true]);

it('refuses a closed or local machine thread to its owner like an unknown host', function (string $step, int $status, string $column, string $value) {
    $this->thread->update([$column => $value]);

    $hidden = handshakeStep($step, HANDSHAKE_HOST, $this->owner);
    $unknown = handshakeStep($step, HANDSHAKE_UNKNOWN_HOST, $this->owner);

    expect($hidden->getStatusCode())->toBe($status)
        ->and(handshakeBody($hidden, HANDSHAKE_HOST))->toBe(handshakeBody($unknown, HANDSHAKE_UNKNOWN_HOST));
})->with([['bounce', 404], ['exchange', 401], ['wake', 404], ['status', 404]])
    ->with(['closed' => ['status', 'closed'], 'local machine' => ['owner_side', 'device']]);

it('takes the owner and a shared person from the bounce through the ticket to the cookie', function (bool $isShared) {
    $user = $this->owner;
    if ($isShared) {
        $user = User::factory()->create();
        ThreadShare::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $user->id]);
    }

    $bounce = $this->actingAs($user)->get(handshakeBounceUrl('https://' . strtoupper(HANDSHAKE_HOST) . '/a?x=1'));

    $bounce->assertRedirectContains('https://' . HANDSHAKE_HOST . '/_yak/auth?ticket=');
    parse_str((string) parse_url($bounce->headers->get('Location'), PHP_URL_QUERY), $query);
    expect($query['to'])->toBe('/a?x=1');

    $exchange = handshakeExchange(HANDSHAKE_HOST, $query['ticket'], $query['to']);
    $exchange->assertStatus(302)->assertHeader('Location', '/a?x=1');
    $cookie = $exchange->headers->getCookies()[0];
    expect([$cookie->getName(), $cookie->getPath(), $cookie->getDomain(), $cookie->isSecure(), $cookie->isHttpOnly(), $cookie->getSameSite()])
        ->toBe(['__Host-yak_preview', '/', null, true, true, 'lax'])
        ->and($exchange->headers->has('X-Frame-Options'))->toBeFalse()
        ->and($exchange->headers->has('Content-Security-Policy'))->toBeFalse()
        ->and($this->access->verifyCookie(HANDSHAKE_HOST, $cookie->getValue()))->toBeTrue();

    handshakeExchange(HANDSHAKE_HOST, $query['ticket'])
        ->assertStatus(401)
        ->assertSee('This preview link has expired. Reload the page to sign in again.')
        ->assertCookieMissing(PreviewAccess::COOKIE_NAME);
})->with(['the owner' => false, 'a shared person' => true]);

it('ends a live cookie when the share is withdrawn', function () {
    $user = User::factory()->create();
    $share = ThreadShare::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $user->id]);
    $cookie = previewCookie(HANDSHAKE_HOST, $user->id);
    expect($this->access->verifyCookie(HANDSHAKE_HOST, $cookie))->toBeTrue();

    $share->delete();

    handshakeGuarded('/internal/threads/preview/wake', HANDSHAKE_HOST, $cookie)->assertNotFound();
    handshakeGuarded('/internal/threads/preview/status', HANDSHAKE_HOST, $cookie)->assertNotFound();
});

it('keeps a teammate who cannot open the repository out of a team preview', function () {
    askGitHubWhoOpensRepositories();
    $repository = Repository::factory()->create(['slug' => 'acme/widgets']);
    $allowed = User::factory()->create();
    $teammate = User::factory()->create(['github_id' => 77]);
    letOpen($repository, RepositoryPermission::Write, $allowed);
    $this->thread->update(['visibility' => 'team']);

    expect($this->access->mayEnter(HANDSHAKE_HOST, $allowed->id))->toBeTrue()
        ->and($this->access->mayEnter(HANDSHAKE_HOST, $teammate->id))->toBeFalse();
});

it('honours a ticket for one minute', function (int $seconds, bool $isHonoured) {
    $ticket = $this->access->mintTicket(HANDSHAKE_HOST, $this->owner);

    $this->travel($seconds)->seconds();

    expect($this->access->redeemTicket(HANDSHAKE_HOST, $ticket))->toBe($isHonoured ? $this->owner->id : null);
})->with([[60, true], [61, false]]);

it('honours a cookie for eight hours', function (int $seconds, bool $isHonoured) {
    $cookie = previewCookie(HANDSHAKE_HOST, $this->owner->id);

    $this->travel($seconds)->seconds();

    expect($this->access->verifyCookie(HANDSHAKE_HOST, $cookie))->toBe($isHonoured);
})->with([[8 * 3600, true], [8 * 3600 + 1, false]]);

it('binds tickets and cookies to one host, one purpose and the signature', function () {
    $second = Thread::factory()->private($this->owner)->create(['preview_hostname' => 't-handshake2.yak.example.com']);
    $ticket = $this->access->mintTicket(HANDSHAKE_HOST, $this->owner);
    $cookie = previewCookie(HANDSHAKE_HOST, $this->owner->id);
    [$payload, $signature] = explode('.', $cookie);
    $forged = rtrim(strtr(base64_encode(HANDSHAKE_HOST . "|{$this->owner->id}|" . (now()->getTimestamp() + 999999)), '+/', '-_'), '=') . '.' . $signature;

    expect($this->access->redeemTicket($second->preview_hostname, $ticket))->toBeNull()
        ->and($this->access->verifyCookie($second->preview_hostname, $cookie))->toBeFalse()
        ->and($this->access->verifyCookie(HANDSHAKE_HOST, $ticket))->toBeFalse()
        ->and($this->access->redeemTicket(HANDSHAKE_HOST, $cookie))->toBeNull()
        ->and($this->access->redeemTicket(HANDSHAKE_HOST, $ticket . 'a'))->toBeNull()
        ->and($this->access->verifyCookie(HANDSHAKE_HOST, $forged))->toBeFalse()
        ->and($this->access->verifyCookie(HANDSHAKE_HOST, $payload))->toBeFalse()
        ->and($this->access->verifyCookie(HANDSHAKE_HOST, 'garbage'))->toBeFalse()
        ->and($this->access->redeemTicket(strtoupper(HANDSHAKE_HOST), $ticket))->toBe($this->owner->id);
});

it('lets nobody who no longer exists in', function () {
    $this->thread->update(['visibility' => 'team']);

    expect($this->access->mayEnter(HANDSHAKE_HOST, 999_999))->toBeFalse();
});

it('falls back to the root path for a return path that leaves the host', function (string $to) {
    handshakeExchange(HANDSHAKE_HOST, $this->access->mintTicket(HANDSHAKE_HOST, $this->owner), $to)
        ->assertStatus(302)
        ->assertHeader('Location', '/');
})->with(['//evil.test', "/\t/evil.test"]);

it('serves the internal preview endpoints to the ingress only', function (string $path) {
    config(['yak.deployments.internal.ingress_ip_cidr' => '10.0.0.0/8']);

    handshakeGuarded($path, HANDSHAKE_HOST, previewCookie(HANDSHAKE_HOST, $this->owner->id))->assertForbidden();
})->with(['/internal/threads/preview/wake', '/internal/threads/preview/status', '/internal/deployments/preview-auth']);

it('sends a visitor without a valid cookie through the signed bounce', function (?string $cookie) {
    config(['app.url' => 'https://yak.example.com']);

    $response = handshakeGuarded('/internal/threads/preview/wake', HANDSHAKE_HOST, $cookie);

    $response->assertStatus(302)->assertRedirectContains('https://yak.example.com/deployments/auth-bounce');
    $location = (string) $response->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    expect($query['to'])->toBe('https://' . HANDSHAKE_HOST . '/docs?a=1')
        ->and($response->headers->has('X-Upstream-Host'))->toBeFalse();
    $this->flushHeaders()->actingAs($this->owner)->get($location)->assertRedirectContains('https://' . HANDSHAKE_HOST . '/_yak/auth?ticket=');
})->with(['no cookie' => null, 'a forged cookie' => 'abc.def']);

it('gives no status to a visitor without a valid cookie, and gives it to the owner', function () {
    handshakeGuarded('/internal/threads/preview/status', HANDSHAKE_HOST, null)->assertNotFound();
    handshakeGuarded('/internal/threads/preview/status', HANDSHAKE_HOST, 'abc.def')->assertNotFound();
    handshakeGuarded('/internal/threads/preview/status', HANDSHAKE_HOST, previewCookie(HANDSHAKE_HOST, $this->owner->id))
        ->assertOk()
        ->assertJsonPath('state', 'destroyed');
});

it('sends an anonymous visitor of the bounce to login and keeps the return address', function () {
    $this->get(handshakeBounceUrl('https://' . HANDSHAKE_HOST . '/a'))
        ->assertRedirect(route('login'))
        ->assertSessionHas('url.intended', 'https://' . HANDSHAKE_HOST . '/a');
    $this->get(handshakeBounceUrl('https://' . HANDSHAKE_UNKNOWN_HOST . '/'))->assertRedirect(route('login'));
});

it('refuses an unsigned bounce', function () {
    $this->actingAs($this->owner)->get('/deployments/auth-bounce?to=' . urlencode('https://' . HANDSHAKE_HOST . '/'))->assertForbidden();
});

it('refuses to bounce to an address outside the preview hosts', function (string $to) {
    $this->actingAs($this->owner)->get(handshakeBounceUrl($to))->assertStatus(400);
})->with([
    'another domain' => 'https://evil.example.org/',
    'a domain that only ends alike' => 'https://evilyak.example.com/',
    'the dashboard itself' => 'https://yak.example.com/',
    'plain http' => 'http://' . HANDSHAKE_HOST . '/',
    'no host' => '/just/a/path',
]);

it('expires the domain wide cookies of earlier releases on a bounce', function () {
    $response = $this->actingAs($this->owner)->get(handshakeBounceUrl('https://' . HANDSHAKE_HOST . '/'));

    $expired = collect($response->headers->getCookies())->filter(fn ($cookie): bool => $cookie->getDomain() === 'yak.example.com' && $cookie->isCleared());
    expect($expired->map->getName()->all())->toContain('yak-session', 'XSRF-TOKEN');
});

it('decides who enters a branch preview by its thread or its repository', function () {
    askGitHubWhoOpensRepositories();
    $repository = Repository::factory()->create(['slug' => 'acme/widgets']);
    $allowed = User::factory()->create();
    $teammate = User::factory()->create(['github_id' => 77]);
    letOpen($repository, RepositoryPermission::Write, $allowed, $this->owner);
    $task = YakTask::factory()->create(['thread_id' => $this->thread->id]);
    BranchDeployment::factory()->running()->create(['hostname' => 'private.preview.test', 'yak_task_id' => $task->id, 'repository_id' => $repository->id]);
    BranchDeployment::factory()->running()->create(['hostname' => 'branch.preview.test', 'repository_id' => $repository->id]);

    expect($this->access->mayEnter('private.preview.test', $this->owner->id))->toBeTrue()
        ->and($this->access->mayEnter('private.preview.test', $allowed->id))->toBeFalse()
        ->and($this->access->mayEnter('branch.preview.test', $allowed->id))->toBeTrue()
        ->and($this->access->mayEnter('branch.preview.test', $teammate->id))->toBeFalse()
        ->and($this->access->targetKind('branch.preview.test'))->toBe('deployment')
        ->and($this->access->targetKind(HANDSHAKE_HOST))->toBe('thread')
        ->and($this->access->targetKind(HANDSHAKE_UNKNOWN_HOST))->toBeNull()
        ->and($this->access->refusesShareCredentials('private.preview.test'))->toBeTrue()
        ->and($this->access->refusesShareCredentials(HANDSHAKE_HOST))->toBeTrue()
        ->and($this->access->refusesShareCredentials('branch.preview.test'))->toBeFalse();

    $this->thread->update(['visibility' => 'team']);

    expect($this->access->refusesShareCredentials('private.preview.test'))->toBeFalse();
});

it('redeems each of two tickets of one person once', function () {
    $first = $this->access->mintTicket(HANDSHAKE_HOST, $this->owner);
    $second = $this->access->mintTicket(HANDSHAKE_HOST, $this->owner);

    expect($this->access->redeemTicket(HANDSHAKE_HOST, $first))->toBe($this->owner->id)
        ->and($this->access->redeemTicket(HANDSHAKE_HOST, $second))->toBe($this->owner->id)
        ->and($this->access->redeemTicket(HANDSHAKE_HOST, $second))->toBeNull();
});
