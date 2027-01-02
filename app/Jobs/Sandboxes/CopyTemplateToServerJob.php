<?php

namespace App\Jobs\Sandboxes;

use App\Enums\TemplateCopyStatus;
use App\Exceptions\BaseImageOutdated;
use App\Models\ActionRun;
use App\Models\SandboxServer;
use App\Models\SandboxTemplateCopy;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Sandboxes\TemplateCopies;
use App\Services\Sandboxes\TemplateTransfer;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Copies one template to one server. A row that is revoked during the copy is removed at the end,
 * with its container.
 */
class CopyTemplateToServerJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const int TIMEOUT_SECONDS = 900;

    public int $timeout = self::TIMEOUT_SECONDS;

    public int $tries = 1;

    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    /** Over the timeout, and short enough that a lost job does not block the next offer of the sync. */
    public int $uniqueFor = 960;

    /** A count and not a time: the sync stamps the row when it queues the job. */
    public readonly int $attemptsAtDispatch;

    public function __construct(public readonly int $copyId, public readonly ?int $actionRunId = null)
    {
        $this->attemptsAtDispatch = (int) SandboxTemplateCopy::query()->whereKey($copyId)->value('attempts');
        // Not yak-deployments: a copy can take ten minutes, and sandboxes and previews wake there.
        $this->onQueue('yak-render');
    }

    /** A run of a person gets its own job, so it always ends; the job of a sync may still wait. */
    public function uniqueId(): string
    {
        return "{$this->copyId}:{$this->actionRunId}";
    }

    /**
     * One transfer at a time on all servers together, and never a delete under a running copy.
     */
    public static function lock(): WithoutOverlapping
    {
        return (new WithoutOverlapping('template-copy'))->shared()->releaseAfter(30)->expireAfter(960);
    }

    /** @return list<WithoutOverlapping> */
    public function middleware(): array
    {
        return [self::lock()];
    }

    /** A job that waits for the lock is released, which must not count against $tries. */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(2);
    }

    public function handle(TemplateTransfer $transfer, SandboxServers $servers, TemplateCopies $copies): void
    {
        $run = $this->run();
        $copy = SandboxTemplateCopy::query()->find($this->copyId);

        if ($copy === null || $copy->status === TemplateCopyStatus::Deleting) {
            $run?->fail('This copy is not needed any more.');

            return;
        }

        if ($copy->status === TemplateCopyStatus::Ready) {
            $run?->succeed();

            return;
        }

        // Another job failed while this one waited; the sync offers the row again after its pause.
        if ($copy->status === TemplateCopyStatus::Failed && $copy->attempts > $this->attemptsAtDispatch) {
            $run?->fail((string) $copy->error);

            return;
        }

        // A job cannot outlive its timeout, so an older start belongs to a lost one.
        if ($copy->status === TemplateCopyStatus::Copying && $copy->started_at > now()->subSeconds(self::TIMEOUT_SECONDS)) {
            $run?->fail('This copy is already running.');

            return;
        }

        if (! $copies->isStillWanted($copy)) {
            $this->discard($copy, $run, $transfer, $servers);

            return;
        }

        if (! $servers->isReachable($copy->server) || $servers->isPaused($copy->server)) {
            $run?->fail("{$copy->server} gives no answer.");

            return;
        }

        if (SandboxServer::isDraining($copy->server)) {
            // Without the stamp of the queue, so the copy starts as soon as the server is used again.
            $copy->updateIfStatus(TemplateCopyStatus::Pending, ['last_attempt_at' => null]);
            $run?->fail("{$copy->server} is draining, so Yak copies nothing to it.");

            return;
        }

        if (! $copy->updateIfStatus($copy->status, ['status' => TemplateCopyStatus::Copying, 'started_at' => now(), 'last_attempt_at' => now()])) {
            $run?->fail('This copy changed before it started. Try again.');

            return;
        }

        $run?->heartbeat();

        try {
            $transfer->copy($copy);
        } catch (Throwable $failure) {
            $this->recordFailure($copy, $failure, $run, $transfer, $servers);

            return;
        }

        if (! $copies->isStillWanted($copy)) {
            $this->discard($copy, $run, $transfer, $servers);

            return;
        }

        if ($copy->updateIfStatus(TemplateCopyStatus::Copying, ['status' => TemplateCopyStatus::Ready, 'ready_at' => now(), 'error' => null])) {
            $run?->succeed();

            return;
        }

        $this->removeRevoked($copy, $transfer, $servers);
        $run?->fail('This copy is not needed any more.');
    }

    /** Retires a row that the main server does not want any more. */
    private function discard(SandboxTemplateCopy $copy, ?ActionRun $run, TemplateTransfer $transfer, SandboxServers $servers): void
    {
        $copy->updateIfStatus($copy->status, ['status' => TemplateCopyStatus::Deleting]);

        $this->removeRevoked($copy, $transfer, $servers);
        $run?->fail('This copy is not needed any more.');
    }

    /** The row stays Copying after a lost job; the sync offers it again. */
    public function failed(?Throwable $failure): void
    {
        $this->run()?->fail('The copy stopped. Try again.');
    }

    private function run(): ?ActionRun
    {
        return $this->actionRunId === null ? null : ActionRun::query()->find($this->actionRunId);
    }

    private function recordFailure(SandboxTemplateCopy $copy, Throwable $failure, ?ActionRun $run, TemplateTransfer $transfer, SandboxServers $servers): void
    {
        Log::channel('yak')->error('Copying a template to a sandbox server failed', [
            'server' => $copy->server,
            'container' => $copy->container,
            'error' => $failure->getMessage(),
        ]);

        $sentence = $this->sentence($copy->server, $failure);

        if (! $copy->updateIfStatus(TemplateCopyStatus::Copying, ['status' => TemplateCopyStatus::Failed, 'error' => $sentence, 'attempts' => $copy->attempts + 1])) {
            $this->removeRevoked($copy, $transfer, $servers);
        }

        $run?->fail($sentence);
    }

    /** A row that cannot be removed now stays Deleting, and the sync offers the delete again. */
    private function removeRevoked(SandboxTemplateCopy $copy, TemplateTransfer $transfer, SandboxServers $servers): void
    {
        if (! $servers->isReachable($copy->server) || $servers->isPaused($copy->server)) {
            return;
        }

        try {
            $transfer->delete($copy);
        } catch (Throwable $failure) {
            DeleteTemplateCopyJob::pause($copy->id, $failure);

            Log::channel('yak')->warning('Removing a revoked template copy failed', [
                'server' => $copy->server,
                'container' => $copy->container,
                'error' => $failure->getMessage(),
            ]);
        }
    }

    /** A person reads this on the page, so it never holds what Incus wrote. */
    private function sentence(string $server, Throwable $failure): string
    {
        $error = $failure->getMessage();

        if ($failure instanceof BaseImageOutdated) {
            return $failure->getMessage();
        }

        if (preg_match('/no space left|out of space|not enough (disk )?space|disk quota exceeded/i', $error) === 1) {
            return "There is not enough disk space on {$server}.";
        }

        if ($failure instanceof ProcessTimedOutException || preg_match('/connection (refused|reset|timed out|closed)|broken pipe|unexpected EOF|websocket|i\/o timeout|no route to host|network is unreachable|deadline exceeded/i', $error) === 1) {
            return "The connection to {$server} stopped during the copy.";
        }

        return 'Incus could not copy the template. The Yak log has the details.';
    }
}
