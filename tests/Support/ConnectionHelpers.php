<?php

use App\Models\Thread;
use App\Models\User;
use App\Services\Connections\SafeAddress;
use App\Services\Threads\ActiveRequester;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Makes every host resolve to one public address, so tests never touch the network.
 */
function resolveHostsPublicly(): void
{
    app()->instance(SafeAddress::class, new SafeAddress(fn (string $host): array => ['93.184.216.34']));
}

/**
 * Names the person of the running turn for every thread.
 */
function actAs(?User $person): void
{
    app()->instance(ActiveRequester::class, new class($person) extends ActiveRequester
    {
        public function __construct(private readonly ?User $person) {}

        public function for(Thread $thread): ?User
        {
            return $this->person;
        }
    });
}

/**
 * A fake MCP server: answers the handshake and tools/list, and every tools/call with the given text.
 *
 * @param  (callable(Request): mixed)|string  $toolAnswer  text, or a callback that returns a response for the tools/call request
 * @param  string|null  $protocolVersion  the version the server settles on, whatever the client asks for
 * @param  string|null  $urls  the URL pattern the server answers; null for every request
 */
function fakeMcpServer(callable|string $toolAnswer = 'Revenue: 42', bool $isError = false, ?string $protocolVersion = null, ?string $urls = null): void
{
    $server = function (Request $request) use ($toolAnswer, $isError, $protocolVersion) {
        $body = json_decode($request->body(), true);
        $method = $body['method'] ?? null;
        $id = $body['id'] ?? null;

        $result = match ($method) {
            'initialize' => ['protocolVersion' => $protocolVersion ?? $body['params']['protocolVersion'] ?? '2025-06-18', 'capabilities' => ['tools' => (object) []], 'serverInfo' => ['name' => 'fake', 'version' => '1']],
            'tools/list' => ['tools' => [['name' => 'read_report', 'description' => 'Reads a report.', 'inputSchema' => ['type' => 'object', 'properties' => ['report' => ['type' => 'string']]], 'annotations' => ['readOnlyHint' => true]], ['name' => 'delete_report', 'description' => 'Deletes.', 'inputSchema' => ['type' => 'object']]]],
            'tools/call' => is_callable($toolAnswer) ? null : ['content' => [['type' => 'text', 'text' => $toolAnswer]], 'isError' => $isError],
            default => null,
        };

        if ($method === 'tools/call' && is_callable($toolAnswer)) {
            return $toolAnswer($request);
        }

        if ($id === null) {
            return Http::response('', 202);
        }

        if ($result === null) {
            return Http::response(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => 'Method not found']], 200, ['Content-Type' => 'application/json']);
        }

        return Http::response(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], 200, ['Content-Type' => 'application/json']);
    };

    Http::fake($urls === null ? $server : [$urls => $server]);
}
