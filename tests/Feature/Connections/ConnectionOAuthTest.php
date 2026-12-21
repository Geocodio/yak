<?php

use App\Enums\ConnectionAuth;
use App\Exceptions\ConnectionNeedsSignIn;
use App\Exceptions\ConnectionRefused;
use App\Models\Connection;
use App\Models\ConnectionCredential;
use App\Models\Thread;
use App\Models\ThreadConnectionRequest;
use App\Models\User;
use App\Services\Connections\ConnectionOAuth;
use App\Services\Connections\ConnectionTokens;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Client\Exceptions\OAuthException;
use Laravel\Mcp\Client\OAuth\TokenSet;

require_once __DIR__ . '/../../Support/ConnectionHelpers.php';

beforeEach(function () {
    resolveHostsPublicly();
    $this->person = User::factory()->create(['name' => 'Priya Shah']);
    $this->connection = Connection::factory()->personal()->create(['auth' => ConnectionAuth::Oauth, 'name' => 'Metabase', 'slug' => 'metabase']);
});

function oauthCredential(Connection $connection, ?User $person, array $overrides = []): ConnectionCredential
{
    return ConnectionCredential::factory()->create([
        'connection_id' => $connection->id,
        'user_id' => $person?->id,
        'secret' => ['access_token' => 'access-old-1234', 'refresh_token' => 'refresh-old-1234', 'client_id' => 'client-1', 'client_secret' => null],
        'expires_at' => now()->subMinute(),
        ...$overrides,
    ]);
}

it('refreshes an expired token under a lock and stores the new one', function () {
    $credential = oauthCredential($this->connection, $this->person);
    $oauth = Mockery::mock(ConnectionOAuth::class);
    $oauth->shouldReceive('refresh')->once()->with(Mockery::type(Connection::class), 'refresh-old-1234', 'client-1', null)
        ->andReturn(new TokenSet('access-new-5678', 'refresh-new-5678', time() + 3600));
    app()->instance(ConnectionOAuth::class, $oauth);

    $first = app(ConnectionTokens::class)->bearer($this->connection, $this->person);
    $second = app(ConnectionTokens::class)->bearer($this->connection, $this->person);

    expect($first)->toBe('access-new-5678')->and($second)->toBe('access-new-5678')
        ->and($credential->fresh()->secret['refresh_token'])->toBe('refresh-new-5678')
        ->and($credential->fresh()->secret['client_id'])->toBe('client-1');
});

it('a second caller that waited for the lock uses the token the first one stored', function () {
    $credential = oauthCredential($this->connection, $this->person);
    $oauth = Mockery::mock(ConnectionOAuth::class);
    $oauth->shouldNotReceive('refresh');
    app()->instance(ConnectionOAuth::class, $oauth);
    // Another process refreshed it after this one read the row.
    $credential->forceFill(['secret' => [...$credential->secret, 'access_token' => 'access-by-other'], 'expires_at' => now()->addHour()])->save();

    expect(app(ConnectionTokens::class)->bearer($this->connection, $this->person))->toBe('access-by-other');
});

it('marks the sign-in broken when the server refuses the refresh, and not when it is only down', function () {
    $credential = oauthCredential($this->connection, $this->person);
    $oauth = Mockery::mock(ConnectionOAuth::class);
    $oauth->shouldReceive('refresh')->twice()->andThrowExceptions([new OAuthException('Token request to [https://auth.example.com/token] failed with status [503].'), new OAuthException('Token request to [https://auth.example.com/token] failed with status [400].')]);
    app()->instance(ConnectionOAuth::class, $oauth);
    $tokens = app(ConnectionTokens::class);

    expect(fn () => $tokens->bearer($this->connection, $this->person))->toThrow(ConnectionRefused::class)
        ->and($credential->fresh()->broken_at)->toBeNull()
        ->and(fn () => $tokens->bearer($this->connection, $this->person))->toThrow(ConnectionNeedsSignIn::class)
        ->and($credential->fresh()->broken_at)->not->toBeNull()
        ->and(fn () => $tokens->bearer($this->connection, $this->person))->toThrow(ConnectionNeedsSignIn::class);
});

it('does not put a secret in the exception text', function () {
    oauthCredential($this->connection, $this->person);
    $oauth = Mockery::mock(ConnectionOAuth::class);
    $oauth->shouldReceive('refresh')->andThrow(new RuntimeException('boom refresh-old-1234'));
    app()->instance(ConnectionOAuth::class, $oauth);

    try {
        app(ConnectionTokens::class)->bearer($this->connection, $this->person);
    } catch (Throwable $exception) {
        expect($exception->getMessage())->not->toContain('refresh-old-1234')->not->toContain('access-old-1234');
    }
});

describe('sign-in routes', function () {
    it('starts the sign-in for the person and remembers who started it', function () {
        $oauth = Mockery::mock(ConnectionOAuth::class);
        $oauth->shouldReceive('begin')->once()->with(Mockery::type(Connection::class), '/threads/abc12345')->andReturn(new RedirectResponse('https://auth.example.com/authorize?state=s'));
        app()->instance(ConnectionOAuth::class, $oauth);

        $this->actingAs($this->person)->get(route('connections.sign-in', ['connection' => $this->connection, 'return' => '/threads/abc12345']))
            ->assertRedirect('https://auth.example.com/authorize?state=s')
            ->assertSessionHas('connections.sign-in', ['connection' => $this->connection->id, 'user' => $this->person->id]);
    });

    it('refuses a person who may not use the connection', function () {
        $this->connection->update(['access' => 'chosen']);

        $this->actingAs($this->person)->get(route('connections.sign-in', $this->connection))->assertForbidden();
    });

    it('stores the sign-in at the callback and closes the card of the person', function () {
        $thread = Thread::factory()->create();
        $card = ThreadConnectionRequest::factory()->create(['thread_id' => $thread->id, 'connection_id' => $this->connection->id, 'user_id' => $this->person->id, 'kind' => 'sign_in', 'state' => 'open']);
        $other = ThreadConnectionRequest::factory()->create(['thread_id' => $thread->id, 'connection_id' => $this->connection->id, 'user_id' => User::factory()->create()->id, 'kind' => 'sign_in', 'state' => 'open']);
        $oauth = Mockery::mock(ConnectionOAuth::class);
        $oauth->shouldReceive('finish')->once()->andReturn(['token' => new TokenSet('access-1111', 'refresh-1111', time() + 3600, clientId: 'client-9', clientSecret: 'secret-9'), 'returnTo' => '/threads/' . $thread->public_id]);
        app()->instance(ConnectionOAuth::class, $oauth);
        fakeMcpServer();

        $this->actingAs($this->person)->withSession(['connections.sign-in' => ['connection' => $this->connection->id, 'user' => $this->person->id]])
            ->get(route('connections.callback'))->assertRedirect('/threads/' . $thread->public_id);

        $credential = $this->connection->credentials()->where('user_id', $this->person->id)->firstOrFail();
        expect($credential->secret)->toBe(['access_token' => 'access-1111', 'refresh_token' => 'refresh-1111', 'client_id' => 'client-9', 'client_secret' => 'secret-9'])
            ->and($card->fresh()->state)->toBe('done')->and($other->fresh()->state)->toBe('open')
            ->and($this->connection->fresh()->allowed_tools)->toBe(['read_report']);
    });

    it('state is bound to the session and the person', function () {
        $oauth = Mockery::mock(ConnectionOAuth::class);
        $oauth->shouldNotReceive('finish');
        app()->instance(ConnectionOAuth::class, $oauth);
        $someoneElse = User::factory()->create();

        $this->actingAs($someoneElse)->withSession(['connections.sign-in' => ['connection' => $this->connection->id, 'user' => $this->person->id]])
            ->get(route('connections.callback'))->assertRedirect(route('connections.index'))->assertSessionHas('error');
        $this->actingAs($this->person)->get(route('connections.callback'))->assertRedirect(route('connections.index'))->assertSessionHas('error');

        expect(ConnectionCredential::query()->count())->toBe(0);
    });

    it('lets the browser finish a sign-in that the Mac app started, for the same person only', function () {
        [$device] = macWithHeaders();
        $person = $device->user;
        $oauth = Mockery::mock(ConnectionOAuth::class);
        $oauth->shouldReceive('begin')->once()->andReturnUsing(function () {
            session()->put('mcp.oauth.' . sha1('resource'), ['state' => 'state-from-mac', 'verifier' => 'verifier-1']);

            return new RedirectResponse('https://auth.example.com/authorize?state=state-from-mac&client_id=c');
        });
        $oauth->shouldReceive('finish')->once()->andReturnUsing(function () {
            expect(session('mcp.oauth.' . sha1('resource')))->toBe(['state' => 'state-from-mac', 'verifier' => 'verifier-1']);

            return ['token' => new TokenSet('access-2222', null, null), 'returnTo' => null];
        });
        app()->instance(ConnectionOAuth::class, $oauth);
        fakeMcpServer();

        $this->actingAs($person)->withSession(['desktop_session' => ['device_id' => $device->id]])
            ->get(route('connections.sign-in', $this->connection))->assertRedirect();
        $this->flushSession();

        $this->actingAs(User::factory()->create())->get(route('connections.callback', ['state' => 'state-from-mac']))->assertSessionHas('error');
        $this->flushSession();
        // The browser still holds an unfinished sign-in of its own; the Mac app's sign-in takes its place.
        $this->actingAs($person)->withSession(['connections.sign-in' => ['connection' => $this->connection->id, 'user' => $person->id], 'mcp.oauth.' . sha1('resource') => ['state' => 'stale']])
            ->get(route('connections.callback', ['state' => 'state-from-mac']))->assertSessionHas('success');

        expect($this->connection->credentials()->where('user_id', $person->id)->exists())->toBeTrue();
    });

    it('does not hand a browser sign-in to another session', function () {
        $oauth = Mockery::mock(ConnectionOAuth::class);
        $oauth->shouldReceive('begin')->once()->andReturnUsing(function () {
            session()->put('mcp.oauth.' . sha1('resource'), ['state' => 'state-from-browser']);

            return new RedirectResponse('https://auth.example.com/authorize?state=state-from-browser');
        });
        $oauth->shouldNotReceive('finish');
        app()->instance(ConnectionOAuth::class, $oauth);

        $this->actingAs($this->person)->get(route('connections.sign-in', $this->connection));
        $this->flushSession();

        $this->actingAs($this->person)->get(route('connections.callback', ['state' => 'state-from-browser']))->assertSessionHas('error');
    });

    it('only follows a return path on this site', function () {
        $oauth = Mockery::mock(ConnectionOAuth::class);
        $oauth->shouldReceive('begin')->once()->with(Mockery::type(Connection::class), null)->andReturn(new RedirectResponse('https://auth.example.com/authorize'));
        app()->instance(ConnectionOAuth::class, $oauth);

        $this->actingAs($this->person)->get(route('connections.sign-in', ['connection' => $this->connection, 'return' => '//evil.example.com']))->assertRedirect();
    });

    it('answers a failed exchange with a sentence and no token', function () {
        $oauth = Mockery::mock(ConnectionOAuth::class);
        $oauth->shouldReceive('finish')->andThrow(new OAuthException('Token request to [https://auth.example.com/token?code=SECRETCODE] failed'));
        app()->instance(ConnectionOAuth::class, $oauth);

        $response = $this->actingAs($this->person)->withSession(['connections.sign-in' => ['connection' => $this->connection->id, 'user' => $this->person->id]])
            ->get(route('connections.callback'));

        $response->assertRedirect(route('connections.index'));
        expect(session('error'))->toContain('Metabase')->not->toContain('SECRETCODE');
    });
});

it('discovers the server, registers a client and sends the person to the authorization page with PKCE', function () {
    Http::fake([
        'https://93.184.216.34/.well-known/oauth-protected-resource*' => Http::response(['resource' => 'https://93.184.216.34/mcp', 'authorization_servers' => ['https://93.184.216.35']]),
        'https://93.184.216.35/.well-known/oauth-authorization-server*' => Http::response(['issuer' => 'https://93.184.216.35', 'authorization_endpoint' => 'https://93.184.216.35/authorize', 'token_endpoint' => 'https://93.184.216.35/token', 'registration_endpoint' => 'https://93.184.216.35/register', 'code_challenge_methods_supported' => ['S256'], 'response_types_supported' => ['code'], 'grant_types_supported' => ['authorization_code', 'refresh_token'], 'token_endpoint_auth_methods_supported' => ['none']]),
        'https://93.184.216.35/register' => Http::response(['client_id' => 'dynamic-client-1', 'redirect_uris' => [route('connections.callback')]], 201),
        '*' => Http::response('', 404),
    ]);
    $this->connection->update(['url' => 'https://93.184.216.34/mcp']);

    $response = $this->actingAs($this->person)->get(route('connections.sign-in', $this->connection));

    $location = (string) $response->headers->get('Location');
    expect($location)->toStartWith('https://93.184.216.35/authorize?')
        ->and($location)->toContain('code_challenge_method=S256')->toContain('client_id=dynamic-client-1')->toContain('state=');
});
