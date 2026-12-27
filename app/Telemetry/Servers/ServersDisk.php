<?php

namespace App\Telemetry\Servers;

final class ServersDisk extends AllServersPanel
{
    protected function title(): string
    {
        return 'Sandbox disk';
    }

    protected function subtitle(): string
    {
        return 'Share of the disk that holds the sandboxes';
    }

    protected function samples(array $servers): array
    {
        return $this->gaugeSamples($servers, fn (string $matchers): string => 'max by (server) (yak_server_sandbox_pool_usage_bytes{' . $matchers . ',state="used"})'
            . ' / max by (server) (yak_server_sandbox_pool_usage_bytes{' . $matchers . ',state="total"})');
    }
}
