<?php

namespace App\Services\Connections;

use App\Exceptions\ConnectionRefused;
use Closure;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Decides whether a connection address may be called: https, no user info, and every address the host resolves to
 * is public, unless the host is listed in `yak.connections.private_hosts`. The caller pins the call to the address
 * returned here, so a name that changes its answer afterwards is not followed.
 */
class SafeAddress
{
    /**
     * Ranges that PHP does not count as private or reserved: shared and special networks, multicast, and the IPv6 forms
     * that carry an IPv4 address inside (mapped, compatible, NAT64, 6to4, Teredo).
     */
    private const array REFUSED_RANGES = [
        '100.64.0.0/10', '192.0.0.0/24', '192.88.99.0/24', '198.18.0.0/15', '224.0.0.0/4',
        '::/96', '::ffff:0:0/96', '64:ff9b::/96', '64:ff9b:1::/48', '2001::/32', '2002::/16', 'fec0::/10', 'ff00::/8',
    ];

    /**
     * @param  (Closure(string): list<string>)|null  $resolver
     */
    public function __construct(private readonly ?Closure $resolver = null) {}

    public function assertAllowed(string $url): ResolvedAddress
    {
        $parts = parse_url($url);
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if (($parts['scheme'] ?? null) !== 'https' || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw new ConnectionRefused('The address must be an https address without a user name.');
        }

        $port = (int) ($parts['port'] ?? 443);
        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : $this->resolve($host);

        if ($addresses === []) {
            throw new ConnectionRefused('The address does not resolve.');
        }

        $isPrivateAllowed = in_array($host, (array) config('yak.connections.private_hosts'), true);

        foreach ($addresses as $address) {
            if (! $isPrivateAllowed && ! $this->isPublic($address)) {
                throw new ConnectionRefused('The address points to a private network, which is not allowed.');
            }
        }

        return new ResolvedAddress($host, $port, $addresses[0]);
    }

    /**
     * @return list<string>
     */
    private function resolve(string $host): array
    {
        if ($this->resolver !== null) {
            return ($this->resolver)($host);
        }

        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
        $addresses = array_values(array_filter(array_map(fn (array $record): ?string => $record['ip'] ?? $record['ipv6'] ?? null, $records)));

        return $addresses !== [] ? $addresses : (@gethostbynamel($host) ?: []);
    }

    private function isPublic(string $address): bool
    {
        // One spelling for each address, so a long or hexadecimal form cannot hide what it is.
        $address = (string) inet_ntop((string) inet_pton($address));

        if (preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $address, $mapped) === 1) {
            $address = $mapped[1];
        }

        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
            && ! IpUtils::checkIp($address, self::REFUSED_RANGES);
    }
}
