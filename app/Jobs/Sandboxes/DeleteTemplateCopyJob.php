<?php

namespace App\Jobs\Sandboxes;

use App\Enums\TemplateCopyStatus;
use App\Models\SandboxTemplateCopy;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Sandboxes\TemplateTransfer;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Removes one retired template copy. A failure leaves the row, and the sync offers it again.
 */
class DeleteTemplateCopyJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = CopyTemplateToServerJob::TIMEOUT_SECONDS;

    public int $tries = 1;

    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    public int $uniqueFor = 960;

    private const int FAILED_PAUSE_MINUTES = 5;

    /** Longer than the pause of a server, so a delete that is too slow does not pause it over and over. */
    private const int TIMED_OUT_PAUSE_MINUTES = 60;

    public function __construct(public readonly int $copyId)
    {
        $this->onQueue('yak-deployments');
    }

    public function uniqueId(): string
    {
        return (string) $this->copyId;
    }

    /** The sync offers no delete of a copy while this key is set. */
    public static function pauseKey(int $copyId): string
    {
        return "sandbox-template-copies:delete-failed:{$copyId}";
    }

    public static function pause(int $copyId, ?Throwable $failure): void
    {
        $minutes = $failure instanceof ProcessTimedOutException ? self::TIMED_OUT_PAUSE_MINUTES : self::FAILED_PAUSE_MINUTES;

        Cache::put(self::pauseKey($copyId), true, now()->addMinutes($minutes));
    }

    public function failed(?Throwable $failure): void
    {
        self::pause($this->copyId, $failure);
    }

    /** @return list<WithoutOverlapping> */
    public function middleware(): array
    {
        return [CopyTemplateToServerJob::lock()];
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(2);
    }

    public function handle(TemplateTransfer $transfer, SandboxServers $servers): void
    {
        $copy = SandboxTemplateCopy::query()->find($this->copyId);

        if ($copy?->status !== TemplateCopyStatus::Deleting || ! $servers->isReachable($copy->server) || $servers->isPaused($copy->server)) {
            return;
        }

        $transfer->delete($copy, TemplateTransfer::LONG_DELETE_SECONDS);
    }
}
