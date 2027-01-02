<?php

namespace App\Jobs\Threads;

use App\Models\ThreadSecretRequest;
use App\Services\Connections\ConnectionReadyTurn;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Tells Claude that it does not get the key, so that it goes on without it.
 */
class ContinueAfterDeclinedSecretJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $requestId)
    {
        $this->onQueue('yak-interactive');
    }

    public function handle(ConnectionReadyTurn $turn): void
    {
        $card = ThreadSecretRequest::query()->find($this->requestId);

        if ($card !== null) {
            $turn->startAfterSecret($card);
        }
    }
}
