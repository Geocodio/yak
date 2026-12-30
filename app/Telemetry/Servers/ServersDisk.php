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
        // The gauge without a `server` label gives the main server its history from before this one.
        $old = fn (string $state): string => 'max(yak_sandbox_pool_usage_bytes{service_name="' . self::mainService() . '",state="' . $state . '"})';

        return $this->gaugeSamples($servers, fn (string $matchers): string => 'max by (server) (yak_server_sandbox_pool_usage_bytes{' . $matchers . ',state="used"})'
            . ' / max by (server) (yak_server_sandbox_pool_usage_bytes{' . $matchers . ',state="total"})'
            . ' or label_replace(' . $old('used') . ' / ' . $old('total') . ', "server", "local", "", "")');
    }
}
