<?php

namespace App\Services\Connections;

use App\Exceptions\ConnectionRefused;
use Closure;

/**
 * Decides whether a connection address may be called: https, no user info, and every address the host resolves to
 * is public, unless the host is listed in `yak.connections.private_hosts`. The caller pins the call to the address
 * returned here, so a name that changes its answer afterwards is not followed.
 */
class SafeAddress
{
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
        if (preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $address, $mapped) === 1) {
            $address = $mapped[1];
        }

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        $long = ip2long($address);

        // 100.64.0.0/10 (shared address space) is not in PHP's reserved list; 0.0.0.0/8 and the IPv6 mapped form are caught above.
        return ! ($long !== false && ($long & 0xFFC00000) === 0x64400000) && ! str_starts_with($address, '::ffff:');
    }
}
