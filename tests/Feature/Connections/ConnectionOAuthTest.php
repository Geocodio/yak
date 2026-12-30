<?php

use App\Exceptions\ConnectionRefused;
use App\Models\Connection;
use App\Services\Connections\ConnectionOAuth;
use App\Services\Connections\SafeAddress;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/../../Support/ConnectionHelpers.php';

beforeEach(function () {
    resolveHostsPublicly();
    $this->connection = Connection::factory()->make(['url' => 'https://93.184.216.34/mcp']);
});

/** A server that offers discovery, registration and tokens. */
function fakeAuthorizationServer(): void
{
    Http::fake([
        'https://93.184.216.34/.well-known/oauth-protected-resource*' => Http::response(['resource' => 'https://93.184.216.34/mcp', 'authorization_servers' => ['https://93.184.216.35']]),
        'https://93.184.216.35/.well-known/oauth-authorization-server*' => Http::response(['issuer' => 'https://93.184.216.35', 'authorization_endpoint' => 'https://93.184.216.35/authorize', 'token_endpoint' => 'https://93.184.216.35/token', 'registration_endpoint' => 'https://93.184.216.35/register', 'code_challenge_methods_supported' => ['S256'], 'response_types_supported' => ['code'], 'grant_types_supported' => ['authorization_code', 'refresh_token'], 'token_endpoint_auth_methods_supported' => ['client_secret_post', 'none']]),
        'https://93.184.216.35/register' => Http::response(['client_id' => 'dynamic-client-1', 'redirect_uris' => [route('connections.callback')]], 201),
        'https://93.184.216.35/token' => Http::response(['access_token' => 'access-1111', 'refresh_token' => 'refresh-1111', 'expires_in' => 3600]),
    ]);
}

it('registers a client, sends the person to sign in with PKCE and exchanges the code that comes back', function () {
    fakeAuthorizationServer();

    $location = app(ConnectionOAuth::class)->begin($this->connection, '/threads/abc12345')->getTargetUrl();
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    expect($location)->toStartWith('https://93.184.216.35/authorize?')
        ->and($query)->toMatchArray(['client_id' => 'dynamic-client-1', 'code_challenge_method' => 'S256', 'redirect_uri' => route('connections.callback')])
        ->and($query['state'])->not->toBeEmpty();

    request()->query->add(['code' => 'code-1', 'state' => $query['state']]);
    ['token' => $token, 'returnTo' => $returnTo] = app(ConnectionOAuth::class)->finish($this->connection);

    expect([$token->accessToken, $token->refreshToken, $token->clientId, $returnTo])->toBe(['access-1111', 'refresh-1111', 'dynamic-client-1', '/threads/abc12345']);
});

it('signs in and refreshes with the client registered on the connection', function () {
    fakeAuthorizationServer();
    $this->connection->oauth_client = ['client_id' => 'own-client', 'client_secret' => 'own-secret'];

    $location = app(ConnectionOAuth::class)->begin($this->connection)->getTargetUrl();
    $token = app(ConnectionOAuth::class)->refresh($this->connection, 'refresh-0000', 'client-7', 'secret-7');

    expect($location)->toContain('client_id=own-client')
        ->and($token->accessToken)->toBe('access-1111');
    Http::assertNotSent(fn (Request $request) => $request->url() === 'https://93.184.216.35/register');
    Http::assertSent(fn (Request $request) => $request->url() === 'https://93.184.216.35/token'
        && $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === 'refresh-0000'
        && $request['client_id'] === 'client-7' && $request['client_secret'] === 'secret-7');
});

it('sends nothing to a connection that resolves to a private address', function (string $step) {
    app()->instance(SafeAddress::class, new SafeAddress(fn (): array => ['10.0.0.5']));
    $this->connection->url = 'https://tools.example.com/mcp';
    $oauth = app(ConnectionOAuth::class);

    expect(fn () => match ($step) {
        'begin' => $oauth->begin($this->connection),
        'finish' => $oauth->finish($this->connection),
        'refresh' => $oauth->refresh($this->connection, 'refresh-0000', 'client-7', null),
    })->toThrow(ConnectionRefused::class);
    Http::assertNothingSent();
})->with(['begin', 'finish', 'refresh']);
