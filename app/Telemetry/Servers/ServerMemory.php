<?php

namespace App\Telemetry\Servers;

final class ServerMemory extends OneServerPanel
{
    protected function title(): string
    {
        return 'Memory';
    }

    protected function subtitle(): string
    {
        return 'In use, and the size of the memory';
    }

    protected function queries(): array
    {
        $matchers = self::machine($this->server) . ',system_memory_state="used"';
        $used = 'avg(system_memory_usage_bytes{' . $matchers . '})';

        return [
            'Used' => $used,
            // No runner or main server writes the size itself.
            'Total' => $used . ' / avg(system_memory_utilization_ratio{' . $matchers . '})',
        ];
    }
}
