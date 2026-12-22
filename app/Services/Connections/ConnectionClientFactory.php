<?php

namespace App\Services\Connections;

use App\Models\Connection;
use App\Models\User;
use Laravel\Mcp\WebClient;

/**
 * Builds the MCP client for one call. The client holds the token, so it is never stored, queued or logged.
 */
class ConnectionClientFactory
{
    public function __construct(private readonly SafeAddress $safeAddress, private readonly ConnectionTokens $tokens) {}

    public function for(Connection $connection, ?User $user): WebClient
    {
        $address = $this->safeAddress->assertAllowed((string) $connection->url);
        $token = $this->tokens->bearer($connection, $user);

        $client = new WebClient(new SafeHttpTransport((string) $connection->url, $address));
        $client->withTimeout((float) config('yak.connections.call_timeout_seconds'))->withoutCache();

        if ($token !== null && $token !== '') {
            $client->withToken($token);
        }

        return $client;
    }
}
