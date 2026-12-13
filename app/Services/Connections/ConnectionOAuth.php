<?php

namespace App\Services\Connections;

use App\Models\Connection;
use Illuminate\Http\RedirectResponse;
use Laravel\Mcp\Client;
use Laravel\Mcp\Client\OAuth\OAuthClient;
use Laravel\Mcp\Client\OAuth\TokenSet;

/**
 * The OAuth sign-in of a connection through laravel/mcp: discovery, dynamic client registration, PKCE, and refresh.
 * The library keeps `state` and the verifier in the session of the person who started the sign-in.
 */
class ConnectionOAuth
{
    public function __construct(private readonly SafeAddress $safeAddress) {}

    public function begin(Connection $connection, ?string $returnTo = null): RedirectResponse
    {
        return $this->client($connection)->redirect($returnTo);
    }

    /**
     * @return array{token: TokenSet, returnTo: ?string}
     */
    public function finish(Connection $connection): array
    {
        $client = $this->client($connection);
        $token = $client->exchangeCallback();

        return ['token' => $token, 'returnTo' => $client->returnTo()];
    }

    public function refresh(Connection $connection, string $refreshToken, ?string $clientId, ?string $clientSecret): TokenSet
    {
        return $this->client($connection)->refreshCredentials($refreshToken, $clientId, $clientSecret);
    }

    private function client(Connection $connection): OAuthClient
    {
        $this->safeAddress->assertAllowed((string) $connection->url);
        $registered = $connection->oauth_client ?? [];

        return Client::web((string) $connection->url)
            ->withOAuth(
                clientId: $registered['client_id'] ?? null,
                clientSecret: $registered['client_secret'] ?? null,
                redirectUri: route('connections.callback'),
            )
            ->oAuthClient();
    }
}
