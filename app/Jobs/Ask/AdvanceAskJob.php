<?php

namespace App\Jobs\Ask;

use App\Models\User;
use App\Services\Ask\AskSessions;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Hands a person's next waiting question to Claude. Holds the id of the person only. */
class AdvanceAskJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** The first question after a new version makes the room, which copies a container and unpacks the runner. */
    public int $timeout = 600;

    public function __construct(public readonly int $personId)
    {
        $this->onQueue('yak-interactive');
    }

    public function handle(AskSessions $sessions): void
    {
        $person = User::query()->find($this->personId);

        if ($person !== null) {
            $sessions->advance($person);
        }
    }
}
