<?php

namespace App\Telemetry\Servers;

final class ServersAwake extends AllServersPanel
{
    protected string $unit = '';

    protected function title(): string
    {
        return 'Awake sandboxes';
    }

    protected function subtitle(): string
    {
        return 'How many run at the same time';
    }

    protected function samples(array $servers): array
    {
        return $this->gaugeSamples($servers, fn (string $matchers): string => 'max by (server) (yak_server_awake_sandboxes{' . $matchers . '})');
    }
}
