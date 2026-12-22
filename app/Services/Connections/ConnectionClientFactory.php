<?php

namespace App\Services\Connections;

use App\Enums\ConnectionKind;
use App\Exceptions\ConnectionRefused;
use App\Models\Connection;
use App\Models\User;
use Laravel\Mcp\Client;
use Laravel\Mcp\WebClient;

/**
 * Builds the MCP client for one call. The client holds the token, so it is never stored, queued or logged.
 */
class ConnectionClientFactory
{
    public function __construct(private readonly SafeAddress $safeAddress, private readonly ConnectionTokens $tokens) {}

    public function for(Connection $connection, ?User $user): Client
    {
        if ($connection->kind === ConnectionKind::Telemetry) {
            return $this->ownTelemetry($connection);
        }

        $address = $this->safeAddress->assertAllowed((string) $connection->url);
        $token = $this->tokens->bearer($connection, $user);

        $client = new WebClient(new SafeHttpTransport((string) $connection->url, $address));
        $client->withTimeout((float) config('yak.connections.call_timeout_seconds'))->withoutCache();

        if ($token !== null && $token !== '') {
            $client->withToken($token);
        }

        return $client;
    }

    /**
     * The telemetry of this Yak is read in this process, with the addresses and token of the System page.
     */
    private function ownTelemetry(Connection $connection): Client
    {
        if (! config('yak.connections.own_telemetry')) {
            throw new ConnectionRefused($connection->name . ' is not set up on this server.');
        }

        return (new Client(new TelemetryTransport($connection->name)))
            ->withTimeout((float) config('yak.connections.call_timeout_seconds'))
            ->withoutCache();
    }
}
