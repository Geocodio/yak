<?php

namespace App\Services\Automations;

use App\Models\Connection;

/**
 * Whether a tool of a connection says that it only reads.
 */
class ConnectionToolKind
{
    /**
     * A tool that does not say so counts as one that writes.
     */
    public function isRead(Connection $connection, string $tool): bool
    {
        $entry = collect($connection->tools)->first(fn (mixed $each): bool => data_get($each, 'name') === $tool);

        return data_get($entry, 'annotations.readOnlyHint', data_get($entry, 'isReadOnly', data_get($entry, 'readOnly'))) === true;
    }

    /**
     * The name that the card lists and `allowed_writes` keeps for a tool that changes something.
     */
    public static function writeName(Connection $connection, string $tool): string
    {
        return "{$connection->slug}.{$tool}";
    }
}
