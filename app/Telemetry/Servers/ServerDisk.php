<?php

namespace App\Telemetry\Servers;

use App\DataTransferObjects\SandboxReference;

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
            . '",server="' . $this->server . '",state="' . $state . '"})'
            // The gauge without a `server` label gives the main server its history from before this one.
            . ($this->server === SandboxReference::LOCAL ? ' or max(yak_sandbox_pool_usage_bytes{service_name="' . self::mainService() . '",state="' . $state . '"})' : '');

        return ['Used' => $gauge('used'), 'Total' => $gauge('total')];
    }
}
