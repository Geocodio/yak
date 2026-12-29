<?php

use App\Services\Connections\ResolvedAddress;
use Symfony\Component\Process\Process;

it('writes the cURL option that pins a host and port to the checked address', function (string $ip, string $written) {
    expect((new ResolvedAddress('tools.example.com', 8443, $ip))->curlOptions())->toBe([CURLOPT_RESOLVE => ["tools.example.com:8443:{$written}"]]);
})->with([
    'IPv4' => ['93.184.216.34', '93.184.216.34'],
    'IPv6 in brackets' => ['2606:2800:220:1::1', '[2606:2800:220:1::1]'],
]);

it('makes cURL reach the pinned address for a name that no resolver knows', function () {
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
    fclose($probe);

    $server = new Process([PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__ . '/../../Support/connection-listener-router.php']);
    $server->start();

    try {
        $server->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'started'));

        $handle = curl_init("http://pinned.connection-test.invalid:{$port}/ok");
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_PROXY => ''] + (new ResolvedAddress('pinned.connection-test.invalid', $port, '127.0.0.1'))->curlOptions());

        expect(curl_exec($handle))->toContain('pinned.connection-test.invalid');
    } finally {
        $server->stop(0);
    }
});
