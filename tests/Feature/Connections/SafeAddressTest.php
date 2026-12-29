<?php

use App\Exceptions\ConnectionRefused;
use App\Services\Connections\SafeAddress;

/** @param array<string, list<string>> $answers */
function safeAddressAnswering(array $answers): SafeAddress
{
    return new SafeAddress(fn (string $host): array => $answers[$host] ?? []);
}

const PRIVATE_NETWORK_SENTENCE = 'The address points to a private network, which is not allowed.';

it('refuses every address in a blocked range', function (string $address) {
    expect(fn () => safeAddressAnswering(['tools.example.com' => [$address]])->assertAllowed('https://tools.example.com/mcp'))
        ->toThrow(ConnectionRefused::class, PRIVATE_NETWORK_SENTENCE);
})->with([
    'this network' => '0.0.0.1',
    'private 10/8' => '10.0.0.1',
    'shared space, first' => '100.64.0.0',
    'shared space, last' => '100.127.255.255',
    'loopback' => '127.0.0.1',
    'metadata' => '169.254.169.254',
    'private 172.16/12' => '172.16.0.1',
    'protocol assignments' => '192.0.0.1',
    '6to4 relay' => '192.88.99.1',
    'private 192.168/16' => '192.168.1.5',
    'benchmark network, first' => '198.18.0.0',
    'benchmark network, last' => '198.19.255.255',
    'multicast' => '224.0.0.1',
    'reserved' => '240.0.0.1',
    'IPv6 unspecified' => '::',
    'IPv6 loopback' => '::1',
    'IPv4-compatible loopback' => '::7f00:1',
    'mapped loopback' => '::ffff:127.0.0.1',
    'mapped loopback in full' => '0:0:0:0:0:ffff:7f00:1',
    'mapped private' => '::ffff:10.0.0.1',
    'NAT64 of the metadata address' => '64:ff9b::a9fe:a9fe',
    'NAT64 of loopback' => '64:ff9b::7f00:1',
    'local NAT64' => '64:ff9b:1::a9fe:a9fe',
    'Teredo' => '2001::1',
    '6to4 of loopback' => '2002:7f00:1::',
    '6to4 of the metadata address' => '2002:a9fe:a9fe::1',
    'unique local' => 'fd00::1',
    'link-local IPv6' => 'fe80::1',
    'site-local IPv6' => 'fec0::1',
    'multicast IPv6' => 'ff02::1',
]);

it('refuses a blocked address that is written in the URL itself', function (string $host) {
    expect(fn () => safeAddressAnswering([])->assertAllowed("https://{$host}/mcp"))->toThrow(ConnectionRefused::class, PRIVATE_NETWORK_SENTENCE);
})->with(['10.0.0.1', '169.254.169.254', '[::1]', '[::ffff:127.0.0.1]', '[0:0:0:0:0:ffff:7f00:1]', '[64:ff9b::a9fe:a9fe]', '[2002:7f00:1::]']);

it('allows the public addresses next to the blocked ranges', function (string $address) {
    expect(safeAddressAnswering(['tools.example.com' => [$address]])->assertAllowed('https://tools.example.com/mcp')->ip)->toBe($address);
})->with(['93.184.216.34', '100.63.255.255', '100.128.0.1', '192.0.1.1', '192.88.100.1', '198.17.255.255', '198.20.0.1', '223.255.255.255', '2606:2800:220:1::1', '2001:4860:4860::8888', '::ffff:93.184.216.34']);

it('refuses an address that is not https, carries a user, has no host or does not resolve', function (string $url, string $sentence) {
    expect(fn () => safeAddressAnswering(['tools.example.com' => ['93.184.216.34']])->assertAllowed($url))->toThrow(ConnectionRefused::class, $sentence);
})->with([
    'http' => ['http://tools.example.com/mcp', 'The address must be an https address without a user name.'],
    'no scheme' => ['//tools.example.com/mcp', 'The address must be an https address without a user name.'],
    'user and password' => ['https://user:pw@tools.example.com/mcp', 'The address must be an https address without a user name.'],
    'user alone' => ['https://user@tools.example.com/mcp', 'The address must be an https address without a user name.'],
    'password alone' => ['https://:pw@tools.example.com/mcp', 'The address must be an https address without a user name.'],
    'no host' => ['https:/mcp', 'The address must be an https address without a user name.'],
    'does not resolve' => ['https://nowhere.example.com/mcp', 'The address does not resolve.'],
]);

it('refuses a host when any of its addresses is private', function (array $addresses) {
    expect(fn () => safeAddressAnswering(['tools.example.com' => $addresses])->assertAllowed('https://tools.example.com/mcp'))
        ->toThrow(ConnectionRefused::class, PRIVATE_NETWORK_SENTENCE);
})->with([
    'private second' => [['93.184.216.34', '192.168.1.5']],
    'private first' => [['192.168.1.5', '93.184.216.34']],
]);

it('returns the lower-case host, the port and the first address to pin the call to', function (string $url, string $host, int $port, string $ip) {
    $address = safeAddressAnswering(['tools.example.com' => ['93.184.216.34', '93.184.216.35']])->assertAllowed($url);

    expect([$address->host, $address->port, $address->ip])->toBe([$host, $port, $ip]);
})->with([
    'default port' => ['https://Tools.Example.com/mcp', 'tools.example.com', 443, '93.184.216.34'],
    'explicit port' => ['https://tools.example.com:8443/mcp', 'tools.example.com', 8443, '93.184.216.34'],
    'literal address is not resolved' => ['https://[2606:2800:220:1::1]/mcp', '2606:2800:220:1::1', 443, '2606:2800:220:1::1'],
]);

it('allows a private address only for a host in the list of private hosts', function () {
    config(['yak.connections.private_hosts' => ['tools.internal']]);
    $addresses = safeAddressAnswering(['tools.internal' => ['10.1.2.3'], 'other.internal' => ['10.1.2.3']]);

    expect($addresses->assertAllowed('https://Tools.internal/mcp')->ip)->toBe('10.1.2.3')
        ->and(fn () => $addresses->assertAllowed('https://other.internal/mcp'))->toThrow(ConnectionRefused::class, PRIVATE_NETWORK_SENTENCE);
});

it('refuses a name that changed to a private address and keeps the first result', function () {
    $answers = [['93.184.216.34'], ['127.0.0.1']];
    $addresses = new SafeAddress(function () use (&$answers): array {
        return array_shift($answers);
    });

    $first = $addresses->assertAllowed('https://tools.example.com/mcp');

    expect(fn () => $addresses->assertAllowed('https://tools.example.com/mcp'))->toThrow(ConnectionRefused::class)
        ->and($first->ip)->toBe('93.184.216.34');
});
