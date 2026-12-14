<?php

namespace App\Http\Resources;

use App\Models\Connection;
use App\Models\User;
use App\Services\Connections\ConnectionAccess;

/**
 * What the settings of a public repo say about the limits: the repo and the connections that are active now, which
 * the limits switch off. The names come from the active connections that the viewer may use, never from code;
 * `hasHiddenConnections` says that other active connections exist whose names the viewer does not see.
 */
final class PublicRepoLimitsData
{
    /**
     * @return array{repo: string, activeConnections: list<string>, hasHiddenConnections: bool}
     */
    public static function for(string $repo, ?User $user): array
    {
        $access = app(ConnectionAccess::class);
        $connections = Connection::query()->where('is_active', true)->orderBy('name')->get();
        $visible = $connections->filter(fn (Connection $connection): bool => $access->mayUse($user, $connection));

        return [
            'repo' => $repo,
            'activeConnections' => array_values($visible->map(fn (Connection $connection): string => $connection->name)->all()),
            'hasHiddenConnections' => $visible->count() < $connections->count(),
        ];
    }
}
