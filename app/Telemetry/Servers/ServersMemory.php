<?php

namespace App\Telemetry\Servers;

final class ServersMemory extends AllServersPanel
{
    protected function title(): string
    {
        return 'Memory in use';
    }

    protected function subtitle(): string
    {
        return 'Share of the memory of each server';
    }

    protected function samples(array $servers): array
    {
        return $this->machineSamples(
            $servers,
            fn (string $main): string => 'avg(system_memory_utilization_ratio{' . $main . ',system_memory_state="used"})',
            fn (string $runners): string => 'avg by (instance) (system_memory_utilization_ratio{' . $runners . ',system_memory_state="used"})',
        );
    }
}
