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
        return $connection->is_active && ! $connection->trashed() && $this->isFor($user, $connection);
    }

    /**
     * Whether the person is one of those the connection is for, also while it is turned off or after it was removed.
     * What a thread read from it stays closed to everybody else.
     */
    public function isFor(?User $user, Connection $connection): bool
    {
        if ($connection->access === Access::Everyone) {
            return true;
        }

        // Whoever asks for many people loads them first, so it takes one query for all.
        return $user !== null && ($connection->relationLoaded('users') ? $connection->users->contains($user) : $connection->users()->whereKey($user->id)->exists());
    }
}
