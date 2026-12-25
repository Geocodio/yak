<?php

namespace App\Console\Commands;

use App\DataTransferObjects\SandboxReference;
use App\Enums\EvictionReason;
use App\Models\CapacitySample;
use App\Models\SandboxEviction;
use App\Models\SandboxServer;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\SandboxCapacity;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('yak:record-capacity')]
#[Description('Record the awake sandbox count with the server memory and CPU use, and prune samples older than 14 days')]
class RecordCapacitySampleCommand extends Command
{
    public const RETENTION_DAYS = 14;

    public function handle(SandboxCapacity $capacity, SandboxManager $sandboxes, SandboxServers $servers): int
    {
        $total = $sandboxes->totalMemoryBytes();

        $this->record(SandboxReference::LOCAL, $capacity->awakeCount(SandboxReference::LOCAL), (int) config('yak.threads.awake_cap'), $total, max(0, $total - $sandboxes->availableMemoryBytes()), $sandboxes->cpuUsedRatio());

        foreach ($servers->names() as $server) {
            $reading = $server === SandboxReference::LOCAL ? null : $servers->reading($server);

            if ($reading === null) {
                continue;
            }

            try {
                $this->record(
                    $server,
                    $capacity->awakeCount($server),
                    SandboxServer::query()->where('name', $server)->value('awake_cap') ?? (int) config('yak.threads.awake_cap'),
                    $reading->memoryTotal,
                    max(0, $reading->memoryTotal - $reading->memoryAvailable),
                    $reading->cpuThreads > 0 ? min(1.0, max(0.0, $reading->load1 / $reading->cpuThreads)) : 0.0,
                );
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        CapacitySample::query()->where('recorded_at', '<', now()->subDays(self::RETENTION_DAYS))->delete();
        SandboxEviction::query()->where('created_at', '<', now()->subDays(self::RETENTION_DAYS))->delete();

        return self::SUCCESS;
    }

    private function record(string $server, int $awakeCount, int $awakeCap, int $memoryTotal, int $memoryUsed, float $cpuUsedRatio): void
    {
        $previous = CapacitySample::query()->where('server', $server)->latest('recorded_at')->first()?->recorded_at;

        CapacitySample::query()->create([
            'server' => $server,
            'recorded_at' => now(),
            'awake_count' => $awakeCount,
            'awake_cap' => $awakeCap,
            'memory_total_bytes' => $memoryTotal,
            'memory_used_bytes' => $memoryUsed,
            'cpu_used_ratio' => $cpuUsedRatio,
            'memory_floor_evictions' => SandboxEviction::query()
                ->where('server', $server)
                ->where('reason', EvictionReason::MemoryFloor->value)
                ->when($previous, fn ($query) => $query->where('created_at', '>', $previous))
                ->count(),
        ]);
    }
}
