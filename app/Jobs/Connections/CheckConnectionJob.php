<?php

namespace App\Jobs\Connections;

use App\Models\Connection;
use App\Services\Connections\ConnectionToolsChecker;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * Refreshes the tool list of a shared connection, so a thread that starts later offers the tools the server has now.
 */
class CheckConnectionJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public readonly int $connectionId) {}

    public function uniqueId(): string
    {
        return (string) $this->connectionId;
    }

    public function handle(ConnectionToolsChecker $checker): void
    {
        $connection = Connection::query()->find($this->connectionId);

        if ($connection !== null && $connection->is_active) {
            $checker->check($connection, null);
        }
    }
}
