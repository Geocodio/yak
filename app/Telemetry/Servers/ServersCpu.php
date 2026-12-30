<?php

namespace App\Telemetry\Servers;

final class ServersCpu extends AllServersPanel
{
    protected function title(): string
    {
        return 'CPU in use';
    }

    protected function subtitle(): string
    {
        return 'Share of all CPU threads in use';
    }

    protected function samples(array $servers): array
    {
        return $this->machineSamples(
            $servers,
            fn (string $main): string => 'avg(system_cpu_utilization_ratio{' . $main . '})',
            // A runner reports each state, so busy is what is not idle.
            fn (string $runners): string => '1 - avg by (instance) (system_cpu_utilization_ratio{' . $runners . ',system_cpu_state="idle"})',
        );
    }
}
