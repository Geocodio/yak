<?php

namespace App\Jobs\Threads;

use App\Services\Threads\WaitingPlace;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Gives free sandbox places to the threads that wait. The sweep each minute does the same, so a lost job only costs time. */
class HandOutSandboxPlacesJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct()
    {
        $this->onQueue('yak-interactive');
    }

    public function handle(WaitingPlace $places): void
    {
        $places->handOut();
    }
}
