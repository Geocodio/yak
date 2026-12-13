<?php

namespace App\Services\Connections;

use App\Enums\ConnectionAccess as Access;
use App\Models\Connection;
use App\Models\User;

/**
 * Who may use a connection: everybody, or the chosen people.
 */
class ConnectionAccess
{
    public function mayUse(?User $user, Connection $connection): bool
    {
        if (! $connection->is_active) {
            return false;
        }

        if ($connection->access === Access::Everyone) {
            return true;
        }

        return $user !== null && $connection->users()->whereKey($user->id)->exists();
    }
}
