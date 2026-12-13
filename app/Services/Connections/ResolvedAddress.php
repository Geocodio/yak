<?php

namespace App\Services\Connections;

/**
 * A checked address of a connection server: the host name and the one public address the call is pinned to.
 */
final readonly class ResolvedAddress
{
    public function __construct(
        public string $host,
        public int $port,
        public string $ip,
    ) {}

    /**
     * The cURL option that keeps the call on the address that was checked.
     *
     * @return array<int, list<string>>
     */
    public function curlOptions(): array
    {
        $address = str_contains($this->ip, ':') ? '[' . $this->ip . ']' : $this->ip;

        return [CURLOPT_RESOLVE => [$this->host . ':' . $this->port . ':' . $address]];
    }
}
