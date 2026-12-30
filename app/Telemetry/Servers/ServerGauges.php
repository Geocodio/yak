<?php

namespace App\Telemetry\Servers;

use App\DataTransferObjects\SandboxReference;
use App\Services\Sandboxes\SandboxServers;
use App\Services\SandboxPoolUsage;
use App\Services\Threads\SandboxCapacity;
use Cbox\Telemetry\Facades\Telemetry as CboxTelemetry;

/**
 * What only the app knows about each server, read from the database, Redis and the cache when
 * telemetry flushes. A server without a current reading gets no sample, so its line ends.
 */
final class ServerGauges
{
    public function register(): void
    {
        CboxTelemetry::gauge(
            'yak.server.awake_sandboxes',
            function (): array {
                $servers = app(SandboxServers::class);
                $samples = [];

                foreach ($servers->names() as $name) {
                    if ($servers->isReachable($name)) {
                        $samples[] = [app(SandboxCapacity::class)->awakeCount($name), ['server' => $name]];
                    }
                }

                return $samples;
            },
            description: 'Sandboxes that are awake on each server',
        );

        CboxTelemetry::gauge(
            'yak.server.sandbox_pool_usage',
            function (): array {
                $servers = app(SandboxServers::class);
                $samples = [];

                foreach ($servers->names() as $name) {
                    if ($name === SandboxReference::LOCAL) {
                        $pool = app(SandboxPoolUsage::class)->cached();
                        [$used, $total] = [$pool['usedBytes'] ?? null, $pool['totalBytes'] ?? null];
                    } else {
                        $reading = $servers->reading($name);
                        [$used, $total] = [$reading?->poolUsed, $reading?->poolTotal];
                    }

                    if ($used !== null && $total !== null && $total > 0) {
                        $samples[] = [$used, ['server' => $name, 'state' => 'used']];
                        $samples[] = [$total, ['server' => $name, 'state' => 'total']];
                    }
                }

                return $samples;
            },
            description: 'Bytes used and size of the sandbox storage pool of each server',
            unit: 'By',
        );
    }
}
