<?php

namespace App\Jobs\Sandboxes;

use App\DataTransferObjects\SandboxReference;
use App\Models\SandboxWarmup;
use App\Models\Thread;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Deletes a container that could not be deleted because its server did not answer, after the thread let go of it. It
 * tries for a day. A container that a row names on that server again stays.
 */
class DeleteUnnamedSandboxJob implements ShouldQueue
{
    use Queueable;

    private const int RETRY_SECONDS = 300;

    /** Above the 300 seconds that a delete may take. */
    public int $timeout = 330;

    /** Zero means no limit, so {@see self::retryUntil()} decides. */
    public int $tries = 0;

    public int $backoff = self::RETRY_SECONDS;

    public function __construct(public readonly string $server, public readonly string $container)
    {
        // The caller clears its row after it queued this.
        $this->delay(60);
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    public function handle(SandboxManager $sandboxes, SandboxServers $servers): void
    {
        if (! $sandboxes instanceof IncusThreadSandboxManager || $this->isNamed()) {
            return;
        }

        if (! $servers->isReachable($this->server) || $servers->isPaused($this->server)) {
            $this->release(self::RETRY_SECONDS);

            return;
        }

        $sandboxes->deleteContainer((string) new SandboxReference($this->server, $this->container));
    }

    private function isNamed(): bool
    {
        return Thread::query()->withoutGlobalScopes()->where('sandbox_container', $this->container)->where('sandbox_host', $this->server)->exists()
            || SandboxWarmup::query()->where('container', $this->container)->where('sandbox_host', $this->server)->exists();
    }
}
