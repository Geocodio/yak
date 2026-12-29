<?php

namespace App\Jobs\Sandboxes;

use App\DataTransferObjects\SandboxReference;
use App\Models\SandboxWarmup;
use App\Models\Thread;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\SandboxCapacity;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;

/**
 * Deletes a container that its server did not delete, after the thread let go of it. It tries for a day. A container
 * that a row names on that server again stays.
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
        // The same workers as a drain. A delete can take minutes, and sandboxes and previews wake on yak-deployments.
        $this->onQueue('yak-one-shots');
        // The caller clears its row after it queued this.
        $this->delay(60);
    }

    /** @return list<WithoutOverlapping> one delete at a time on each server, so one that hangs holds one worker only */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->server))->releaseAfter(60)->expireAfter($this->timeout + 30)];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    public function handle(SandboxManager $sandboxes, SandboxServers $servers): void
    {
        if (! $sandboxes instanceof IncusThreadSandboxManager) {
            return;
        }

        $thread = $this->thread();

        if ($thread === null) {
            $this->deleteUnlessNamed($sandboxes, $servers);

            return;
        }

        // A new sandbox of the thread can take the name again, so none starts between the check and the delete.
        $lock = Cache::lock(SandboxCapacity::sandboxLockName($thread), $this->timeout + 30);

        if (! $lock->get()) {
            $this->release(self::RETRY_SECONDS);

            return;
        }

        try {
            // A copy of the parent is made under a lock of its own.
            SandboxCapacity::isChildStarting($thread) ? $this->release(self::RETRY_SECONDS) : $this->deleteUnlessNamed($sandboxes, $servers);
        } finally {
            $lock->release();
        }
    }

    private function deleteUnlessNamed(IncusThreadSandboxManager $sandboxes, SandboxServers $servers): void
    {
        if ($this->isNamed()) {
            return;
        }

        if (! $servers->isReachable($this->server) || $servers->isPaused($this->server)) {
            $this->release(self::RETRY_SECONDS);

            return;
        }

        $sandboxes->deleteContainer((string) new SandboxReference($this->server, $this->container));
    }

    /** The thread whose sandboxes get this name. A warm sandbox has a name of its own, which nothing takes again. */
    private function thread(): ?Thread
    {
        return preg_match('/^yak-thread-(\d+)$/D', $this->container, $match) === 1
            ? Thread::query()->withoutGlobalScopes()->find((int) $match[1])
            : null;
    }

    private function isNamed(): bool
    {
        // A row without a server means the main one.
        $hosts = $this->server === SandboxReference::LOCAL ? [null, '', $this->server] : [$this->server];

        return Thread::query()->withoutGlobalScopes()->where('sandbox_container', $this->container)->pluck('sandbox_host')->intersect($hosts)->isNotEmpty()
            || SandboxWarmup::query()->where('container', $this->container)->pluck('sandbox_host')->intersect($hosts)->isNotEmpty();
    }
}
