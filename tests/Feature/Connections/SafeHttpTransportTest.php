<?php

use App\Services\Connections\ResolvedAddress;
use App\Services\Connections\SafeHttpTransport;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Client\Exceptions\AuthorizationRequiredException;
use Symfony\Component\Process\Process;

/**
 * Starts a real local listener; the test talks to it by a name that no resolver knows, so only the pinned address can reach it.
 *
 * @return array{0: Process, 1: int}
 */
function startConnectionListener(): array
{
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(stream_socket_get_name($probe, false), strrpos(stream_socket_get_name($probe, false), ':') + 1);
    fclose($probe);

    $process = new Process([PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/../../Support/connection-listener-router.php'], null, ['PHP_CLI_SERVER_WORKERS' => '1']);
    $process->start();

    for ($attempt = 0; $attempt < 50; $attempt++) {
        if (@fsockopen('127.0.0.1', $port, $errorCode, $errorMessage, 0.1) !== false) {
            return [$process, $port];
        }

        usleep(100_000);
    }

    $process->stop();
    throw new RuntimeException('The test listener did not start.');
}

function transportFor(int $port, string $path): SafeHttpTransport
{
    return new SafeHttpTransport('http://pinned.connection-test.invalid:' . $port . $path, new ResolvedAddress('pinned.connection-test.invalid', $port, '127.0.0.1'));
}

const PING = '{"jsonrpc":"2.0","id":1,"method":"ping"}';

it('contacts the pinned address, not the one the name resolves to', function () {
    [$process, $port] = startConnectionListener();

    try {
        $transport = transportFor($port, '/ok');
        $transport->send(PING);

        expect($transport->receive())->toContain('pinned.connection-test.invalid');
    } finally {
        $process->stop();
    }
});

it('cuts off a body over the limit', function () {
    config(['yak.connections.max_response_bytes' => 10_000]);
    [$process, $port] = startConnectionListener();

    try {
        expect(fn () => transportFor($port, '/big')->send(PING))->toThrow(Exception::class, 'more data');
    } finally {
        $process->stop();
    }
});

it('says the answer is too large when the server declares a length over the limit', function () {
    config(['yak.connections.max_response_bytes' => 10_000]);
    [$process, $port] = startConnectionListener();

    try {
        expect(fn () => transportFor($port, '/big-declared')->send(PING))->toThrow(Exception::class, 'more data');
    } finally {
        $process->stop();
    }
});

it('tells a server that cannot be reached apart from one that is slow', function () {
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(stream_socket_get_name($probe, false), strrpos(stream_socket_get_name($probe, false), ':') + 1);
    fclose($probe);

    expect(fn () => transportFor($port, '/ok')->send(PING))->toThrow(Exception::class, 'could not be reached');
});

it('treats a 401 as a sign-in that is gone and a plain 403 as a refusal of this call', function () {
    [$process, $port] = startConnectionListener();

    try {
        expect(fn () => transportFor($port, '/expired')->send(PING))->toThrow(AuthorizationRequiredException::class)
            ->and(fn () => transportFor($port, '/forbidden')->send(PING))->toThrow(Exception::class, 'did not permit');
    } finally {
        $process->stop();
    }
});

it('treats a 403 with invalid_token as a sign-in that is gone', function () {
    Http::fake(['*' => Http::response('', 403, ['WWW-Authenticate' => 'Bearer error="invalid_token"'])]);

    expect(fn () => (new SafeHttpTransport('https://tools.example.com/mcp', new ResolvedAddress('tools.example.com', 443, '93.184.216.34')))->send(PING))
        ->toThrow(AuthorizationRequiredException::class);
});
