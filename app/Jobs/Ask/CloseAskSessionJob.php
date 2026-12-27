<?php

namespace App\Jobs\Ask;

use App\Models\AskSession;
use App\Services\Ask\AskRoom;
use App\Services\Threads\Contracts\BrokerStreams;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Removes what an ended session left: its text in Redis, and its processes and files in the room. */
class CloseAskSessionJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    public int $timeout = 60;

    public function __construct(public readonly int $sessionId)
    {
        $this->onQueue('yak-interactive');
    }

    public function handle(BrokerStreams $streams, AskRoom $room): void
    {
        $session = AskSession::query()->find($this->sessionId);

        if ($session !== null) {
            $streams->delete($session->channel());
            $room->dismiss($session);
        }
    }
}
