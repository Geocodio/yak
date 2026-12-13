<?php

use App\Exceptions\ConnectionRefused;
use App\Services\Connections\SafeAddress;
use App\Services\Connections\SafeHttpTransport;
use Illuminate\Support\Facades\Http;

function addressOf(array $answers): SafeAddress
{
    return new SafeAddress(fn (string $host): array => $answers[$host] ?? []);
}

it('http, private, loopback, link-local and metadata addresses are refused', function (string $url, array $answers) {
    expect(fn () => addressOf($answers)->assertAllowed($url))->toThrow(ConnectionRefused::class);
})->with([
    'http' => ['http://tools.example.com/mcp', ['tools.example.com' => ['93.184.216.34']]],
    'user info' => ['https://user:pw@tools.example.com/mcp', ['tools.example.com' => ['93.184.216.34']]],
    'private literal' => ['https://10.0.0.1/mcp', []],
    'loopback name' => ['https://localhost/mcp', ['localhost' => ['127.0.0.1']]],
    'ipv6 loopback' => ['https://[::1]/mcp', []],
    'mapped loopback' => ['https://[::ffff:127.0.0.1]/mcp', []],
    'metadata' => ['https://169.254.169.254/latest', []],
    'link-local ipv6' => ['https://tools.example.com/mcp', ['tools.example.com' => ['fe80::1']]],
    'shared space' => ['https://tools.example.com/mcp', ['tools.example.com' => ['100.64.0.1']]],
    'one private among public' => ['https://tools.example.com/mcp', ['tools.example.com' => ['93.184.216.34', '192.168.1.5']]],
    'mapped loopback in full' => ['https://[0:0:0:0:0:ffff:7f00:1]/mcp', []],
    'NAT64 of the metadata address' => ['https://[64:ff9b::a9fe:a9fe]/mcp', []],
    'NAT64 of loopback' => ['https://tools.example.com/mcp', ['tools.example.com' => ['64:ff9b::7f00:1']]],
    'local NAT64' => ['https://[64:ff9b:1::a9fe:a9fe]/mcp', []],
    '6to4 of loopback' => ['https://[2002:7f00:1::]/mcp', []],
    '6to4 of the metadata address' => ['https://[2002:a9fe:a9fe::1]/mcp', []],
    'IPv4-compatible loopback' => ['https://[::7f00:1]/mcp', []],
    'Teredo' => ['https://[2001::1]/mcp', []],
    'site-local ipv6' => ['https://[fec0::1]/mcp', []],
    'multicast ipv6' => ['https://[ff02::1]/mcp', []],
    'protocol assignments' => ['https://192.0.0.1/mcp', []],
    'benchmark network' => ['https://198.18.0.1/mcp', []],
    '6to4 relay' => ['https://192.88.99.1/mcp', []],
    'multicast' => ['https://224.0.0.1/mcp', []],
    'does not resolve' => ['https://nowhere.example.com/mcp', []],
]);

it('allows a public host and pins the call to its address', function () {
    $address = addressOf(['tools.example.com' => ['93.184.216.34']])->assertAllowed('https://tools.example.com:8443/mcp');

    expect($address->ip)->toBe('93.184.216.34')
        ->and($address->curlOptions())->toBe([CURLOPT_RESOLVE => ['tools.example.com:8443:93.184.216.34']]);
});

it('allows public addresses next to the refused ranges', function (string $address) {
    expect(addressOf(['tools.example.com' => [$address]])->assertAllowed('https://tools.example.com/mcp')->ip)->toBe($address);
})->with(['93.184.216.34', '100.63.255.255', '198.17.0.1', '192.0.1.1', '2606:2800:220:1::1', '2001:4860:4860::8888', '::ffff:93.184.216.34']);

it('hosts in YAK_CONNECTIONS_PRIVATE_HOSTS are allowed', function () {
    config(['yak.connections.private_hosts' => ['tools.internal']]);

    expect(addressOf(['tools.internal' => ['10.1.2.3']])->assertAllowed('https://tools.internal/mcp')->ip)->toBe('10.1.2.3')
        ->and(fn () => addressOf(['other.internal' => ['10.1.2.3']])->assertAllowed('https://other.internal/mcp'))->toThrow(ConnectionRefused::class);
});

it('a name that changes its address between check and call is refused', function () {
    $answers = [['93.184.216.34'], ['127.0.0.1']];
    $address = new SafeAddress(function () use (&$answers): array {
        return array_shift($answers);
    });

    $first = $address->assertAllowed('https://tools.example.com/mcp');
    $transport = new SafeHttpTransport('https://tools.example.com/mcp', $first);

    expect($transport->requestOptions()['curl'][CURLOPT_RESOLVE])->toBe(['tools.example.com:443:93.184.216.34'])
        ->and($transport->requestOptions()['allow_redirects'])->toBeFalse()
        ->and(fn () => $address->assertAllowed('https://tools.example.com/mcp'))->toThrow(ConnectionRefused::class);
});

it('a redirect is not followed', function () {
    Http::fake(['*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/'])]);
    $transport = new SafeHttpTransport('https://tools.example.com/mcp', addressOf(['tools.example.com' => ['93.184.216.34']])->assertAllowed('https://tools.example.com/mcp'));

    expect(fn () => $transport->send('{"jsonrpc":"2.0","id":1,"method":"ping"}'))->toThrow(Exception::class);
    Http::assertSentCount(1);
});

it('refuses an answer larger than the limit', function () {
    config(['yak.connections.max_response_bytes' => 100]);
    Http::fake(['*' => Http::response(str_repeat('x', 500), 200)]);
    $transport = new SafeHttpTransport('https://tools.example.com/mcp', addressOf(['tools.example.com' => ['93.184.216.34']])->assertAllowed('https://tools.example.com/mcp'));

    expect(fn () => $transport->send('{"jsonrpc":"2.0","id":1,"method":"ping"}'))->toThrow(Exception::class);
});
