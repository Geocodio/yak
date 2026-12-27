<?php

namespace App\Telemetry\Servers;

final class ServerDisk extends OneServerPanel
{
    protected function title(): string
    {
        return 'Sandbox disk';
    }

    protected function subtitle(): string
    {
        return 'Used, and the size of the disk that holds the sandboxes';
    }

    protected function queries(): array
    {
        $gauge = fn (string $state): string => 'max(yak_server_sandbox_pool_usage_bytes{service_name="' . self::mainService()
            . '",server="' . $this->server . '",state="' . $state . '"})';

        return ['Used' => $gauge('used'), 'Total' => $gauge('total')];
    }
}
