<?php

use App\Services\Connections\ResolvedAddress;
use App\Services\Connections\SafeHttpTransport;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Client\Exceptions\AuthorizationRequiredException;
use Laravel\Mcp\Client\Exceptions\TransportException;
use Laravel\Mcp\Enums\ProtocolVersion;
use Laravel\Mcp\Exceptions\ClientException;
use Laravel\Mcp\Exceptions\SessionExpiredException;

const TRANSPORT_PING = '{"jsonrpc":"2.0","id":1,"method":"ping"}';

function pinnedTransport(): SafeHttpTransport
{
    return new SafeHttpTransport('https://tools.example.com/mcp', new ResolvedAddress('tools.example.com', 443, '93.184.216.34'));
}

/** What the transport has queued, or null when there is nothing to read. */
function receivedFrom(SafeHttpTransport $transport): ?string
{
    try {
        return $transport->receive();
    } catch (ClientException) {
        return null;
    }
}

it('pins the request to the checked address and does not follow a redirect', function () {
    $options = [];
    Http::fake(['tools.example.com/*' => function (Request $request, array $sent) use (&$options) {
        $options = $sent;

        return Http::response('', 302, ['Location' => 'http://169.254.169.254/']);
    }]);

    expect(fn () => pinnedTransport()->send(TRANSPORT_PING))->toThrow(TransportException::class, 'The server answered with status 302.');

    expect($options['curl'])->toBe([CURLOPT_RESOLVE => ['tools.example.com:443:93.184.216.34']])
        ->and($options['allow_redirects'])->toBeFalse();
    Http::assertSentCount(1);
});

it('tells a slow server apart from one that cannot be reached', function (string $error, string $sentence) {
    Http::fake(['tools.example.com/*' => fn () => throw new ConnectionException($error)]);

    expect(fn () => pinnedTransport()->send(TRANSPORT_PING))->toThrow(ClientException::class, $sentence);
})->with([
    'timeout' => ['cURL error 28: Operation timed out', 'The server did not answer in time.'],
    'refused' => ['cURL error 7: Failed to connect', 'The server could not be reached.'],
]);

it('asks for a sign-in on a 401 and on a 403 with invalid_token', function (int $status, array $headers) {
    Http::fake(['tools.example.com/*' => Http::response('', $status, $headers)]);

    expect(fn () => pinnedTransport()->send(TRANSPORT_PING))->toThrow(AuthorizationRequiredException::class);
})->with([
    '401' => [401, []],
    '403 with invalid_token' => [403, ['WWW-Authenticate' => 'Bearer error="invalid_token"']],
]);

it('reads a plain 403 as a refusal of this call', function () {
    Http::fake(['tools.example.com/*' => Http::response('', 403)]);

    expect(fn () => pinnedTransport()->send(TRANSPORT_PING))->toThrow(TransportException::class, 'The server did not permit this call.');
});

it('reads a 404 as an ended session only when there was a session', function () {
    Http::fake(['tools.example.com/*' => Http::sequence()->push('', 404)->push('{"jsonrpc":"2.0","id":1,"result":{}}', 200, ['MCP-Session-Id' => 'session-1'])->push('', 404)->push('{"jsonrpc":"2.0","id":1,"result":{}}', 200, ['MCP-Session-Id' => 'session-2'])]);
    $transport = pinnedTransport();
    $transport->useProtocol(ProtocolVersion::V2025_06_18);

    expect(fn () => $transport->send(TRANSPORT_PING))->toThrow(TransportException::class, 'status 404');

    $transport->useProtocol(ProtocolVersion::V2025_06_18);
    $transport->send(TRANSPORT_PING);
    expect(fn () => $transport->send(TRANSPORT_PING))->toThrow(SessionExpiredException::class);

    Http::assertSent(fn (Request $request) => $request->header('MCP-Session-Id') === ['session-1']);
    // Leaving a live session behind sends nothing: that request could not be pinned.
    $transport->useProtocol(ProtocolVersion::V2025_06_18);
    $transport->send(TRANSPORT_PING);
    $transport->disconnect();
    Http::assertSentCount(4);
});

it('queues what the server answered', function (string $body, int $status, string $type, ?string $queued) {
    Http::fake(['tools.example.com/*' => Http::response($body, $status, ['Content-Type' => $type])]);
    $transport = pinnedTransport();

    $transport->send(TRANSPORT_PING);

    expect(receivedFrom($transport))->toBe($queued);
})->with([
    'an error in the protocol with an error status' => ['{"jsonrpc":"2.0","id":1,"error":{"code":-1,"message":"no"}}', 400, 'application/json', '{"jsonrpc":"2.0","id":1,"error":{"code":-1,"message":"no"}}'],
    'an event stream' => ["event: message\ndata: {\"id\":1}\n\n", 200, 'text/event-stream', '{"id":1}'],
    'accepted' => ['ignored', 202, 'text/plain', null],
    'empty' => ['', 200, 'application/json', null],
]);

it('reads an initialize answer of 2025-03-26 as 2025-06-18 and leaves other answers alone', function (string $body, string $read) {
    Http::fake(['tools.example.com/*' => Http::response($body)]);
    $transport = pinnedTransport();

    $transport->send(TRANSPORT_PING);

    expect($transport->receive())->toBe($read);
})->with([
    'initialize' => ['{"result":{"protocolVersion":"2025-03-26","serverInfo":{"name":"a/b"}}}', '{"result":{"protocolVersion":"2025-06-18","serverInfo":{"name":"a/b"}}}'],
    'older version' => ['{"result":{"protocolVersion":"2024-11-05","serverInfo":{}}}', '{"result":{"protocolVersion":"2024-11-05","serverInfo":{}}}'],
    'not an initialize answer' => ['{"result":{"protocolVersion":"2025-03-26"}}', '{"result":{"protocolVersion":"2025-03-26"}}'],
]);
