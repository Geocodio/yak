<?php

namespace App\Telemetry\Servers;

final class ServerCpu extends OneServerPanel
{
    protected string $unit = '';

    protected function title(): string
    {
        return 'CPU load average';
    }

    protected function subtitle(): string
    {
        // Only a runner says how many threads it has.
        $threads = $this->servers()->reading($this->server)?->cpuThreads;

        return 'Processes that run or wait.' . ($threads === null ? '' : " This server has {$threads} threads.");
    }

    protected function queries(): array
    {
        $queries = [];

        foreach (['1m', '5m', '15m'] as $window) {
            $queries[$window] = 'avg(system_cpu_load_average_' . $window . '{' . self::machine($this->server) . '})';
        }

        return $queries;
    }
}
