<?php

namespace App\Http\Resources;

use App\Models\Connection;

/**
 * What the settings of a public repo say about the limits: the repo and the connections that are active now, which
 * the limits switch off. The names come from the active connections, never from code.
 */
final class PublicRepoLimitsData
{
    /**
     * @return array{repo: string, activeConnections: list<string>}
     */
    public static function for(string $repo): array
    {
        return [
            'repo' => $repo,
            'activeConnections' => array_values(Connection::query()->where('is_active', true)->orderBy('name')->get()->map(fn (Connection $connection): string => $connection->name)->all()),
        ];
    }
}
