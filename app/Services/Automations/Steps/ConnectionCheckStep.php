<?php

namespace App\Services\Automations\Steps;

use App\Models\Connection;
use App\Models\Repository;
use App\Models\User;
use App\Services\Automations\ConnectionToolKind;
use App\Services\Connections\ConnectionAccess;
use App\Services\Connections\ConnectionCaller;
use App\Services\Connections\ConnectionCheckReader;
use Closure;

/**
 * Reads one number from a connection tool, as the check of an automation does, and has an item when the number is
 * above `above` or below `below`. Without either limit it has an item for every reading.
 */
class ConnectionCheckStep implements CodeStep
{
    public function __construct(
        private readonly ConnectionCaller $caller,
        private readonly ConnectionCheckReader $reader,
        private readonly ConnectionAccess $access,
        private readonly ConnectionToolKind $toolKind,
    ) {}

    public function name(): string
    {
        return 'connection_check';
    }

    public function label(): string
    {
        return 'Check a number from a connection';
    }

    public function defaults(): array
    {
        return ['connection_id' => null, 'tool' => null, 'arguments' => [], 'path' => null, 'above' => null, 'below' => null];
    }

    public function items(Repository $repository, array $settings, bool $isDryRun, Closure $say): array
    {
        $settings += $this->defaults();
        $connection = is_numeric($settings['connection_id']) ? Connection::query()->find((int) $settings['connection_id']) : null;

        if ($connection === null || ! is_string($settings['tool']) || ! is_string($settings['path'])) {
            $say('The check has no connection, tool or path to read.');

            return [];
        }

        $person = is_numeric($settings['as_user_id'] ?? null) ? User::query()->find((int) $settings['as_user_id']) : null;

        if ($person === null || ! $this->access->mayUse($person, $connection)) {
            $say("{$connection->name} is not available to the person this automation acts for.");

            return [];
        }

        // A check only reads a number; a tool that changes something never runs from here.
        if (! $this->toolKind->isRead($connection, $settings['tool'])) {
            $say("The check may only read, and {$settings['tool']} can change something.");

            return [];
        }

        $answer = $this->caller->call($connection, $person, $settings['tool'], (array) $settings['arguments']);

        if ($answer->isError) {
            $say("{$connection->name} did not answer.");

            return [];
        }

        $reading = $this->reader->number($answer->text, $settings['path']);

        if ($reading === null) {
            $say('Could not read a number from the check.');

            return [];
        }

        if (($settings['above'] !== null && $reading <= $settings['above']) || ($settings['below'] !== null && $reading >= $settings['below'])) {
            return [];
        }

        return [new WorkItem("connection-check:{$connection->id}:{$settings['tool']}", "{$connection->name} reads {$reading}", null, ['connection' => $connection->name, 'tool' => $settings['tool'], 'reading' => $reading])];
    }
}
