<?php

namespace App\Telemetry\Servers;

final class ServersNetworkIn extends AllServersPanel
{
    protected string $unit = 'bytes';

    protected bool $perSecond = true;

    protected function title(): string
    {
        return 'Network, received';
    }

    protected function subtitle(): string
    {
        return 'Per second';
    }

    protected function samples(array $servers): array
    {
        $selector = fn (string $matchers): string => 'rate(system_network_io_bytes_total{' . $matchers . ',network_io_direction="receive"}[' . $this->rateWindow() . '])';

        return $this->machineSamples(
            $servers,
            fn (string $main): string => 'sum(' . $selector($main) . ')',
            fn (string $runners): string => 'sum by (instance) (' . $selector($runners) . ')',
        );
    }
}
