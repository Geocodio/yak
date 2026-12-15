<?php

namespace App\Jobs\Settings;

use App\Jobs\Concerns\ReportsToActionRun;
use App\Models\Connection;
use App\Models\User;
use App\Services\Connections\ConnectionToolsChecker;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Asks a connection's server for its tools on behalf of the person who pressed Check or added it. A new
 * connection starts with the tools that only read allowed.
 */
class CheckConnectionToolsJob implements ShouldQueue
{
    use Queueable, ReportsToActionRun;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public readonly int $connectionId, public readonly int $userId, public readonly int $actionRunId)
    {
        $this->onQueue('default');
    }

    public static function runKind(Connection $connection): string
    {
        return "connection.check:{$connection->id}";
    }

    public function handle(ConnectionToolsChecker $checker): void
    {
        $run = $this->pendingRun();

        if ($run === null) {
            return;
        }

        $connection = Connection::query()->find($this->connectionId);

        if ($connection === null) {
            $run->fail('The connection was removed before the check finished.');

            return;
        }

        $run->heartbeat("Asking {$connection->name} for its tools…");

        if (! $checker->check($connection, User::query()->find($this->userId))) {
            $run->fail((string) $connection->last_error);

            return;
        }

        if ($connection->allowed_tools === null) {
            $checker->allowReadOnly($connection);
        }

        $run->succeed(['toolCount' => count($connection->tools ?? [])]);
    }
}
