<?php

namespace App\Services\Connections;

use App\Enums\ConnectionAccess as Access;
use App\Enums\ConnectionKind;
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

    /** Yak reads Linear with its own sign-in, so whoever shows or uses what it read asks here first. Null is work that everybody sees. */
    public function mayUseLinear(?User $user): bool
    {
        return Connection::query()->where('kind', ConnectionKind::Linear)->get()->every(fn (Connection $linear): bool => $this->mayUse($user, $linear));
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

        return $user !== null && $connection->users()->whereKey($user->id)->exists();
    }
}
