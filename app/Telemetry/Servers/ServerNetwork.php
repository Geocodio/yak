<?php

namespace App\Telemetry\Servers;

final class ServerNetwork extends OneServerPanel
{
    protected bool $perSecond = true;

    protected function title(): string
    {
        return 'Network';
    }

    protected function subtitle(): string
    {
        return 'Received and sent per second';
    }

    protected function queries(): array
    {
        $rate = fn (string $direction): string => 'sum(rate(system_network_io_bytes_total{' . self::machine($this->server)
            . ',network_io_direction="' . $direction . '"}[' . $this->rateWindow() . ']))';

        return ['Received' => $rate('receive'), 'Sent' => $rate('transmit')];
    }
}
