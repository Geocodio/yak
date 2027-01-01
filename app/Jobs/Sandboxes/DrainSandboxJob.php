<?php

namespace App\Jobs\Sandboxes;

use App\Services\Sandboxes\ServerDrain;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Throwable;

/** Saves the work of one thread and deletes its sandbox on a server that drains. */
class DrainSandboxJob implements ShouldQueue
{
    use Queueable;

    public const int TIMEOUT_SECONDS = 900;

    public int $timeout = self::TIMEOUT_SECONDS;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public readonly int $threadId, public readonly string $server, public readonly string $mark)
    {
        // Nobody waits for it, and sandboxes and previews wake on yak-deployments.
        $this->onQueue('yak-one-shots');
    }

    public function handle(ServerDrain $drain): void
    {
        $drain->removeSandbox($this->threadId, $this->server, $this->mark);
    }

    public function failed(?Throwable $failure): void
    {
        // The queue delivered it a second time. The first one can still run, and its mark runs out when it does not.
        if ($failure instanceof MaxAttemptsExceededException && ! $failure instanceof TimeoutExceededException) {
            return;
        }

        app(ServerDrain::class)->removalFailed($this->threadId, $this->mark);
    }
}
