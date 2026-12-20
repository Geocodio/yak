<?php

namespace App\Http\Resources;

use App\Enums\ConnectionsOffReason;
use App\Models\Connection;
use App\Models\Thread;
use App\Models\User;
use App\Services\Connections\ConnectionAccess;
use App\Services\Threads\PublicRepos\PublicRepoConnectionGate;

/**
 * What the settings of a public repo say about the limits: the repo and the connections that are active now, which
 * the limits switch off. The names come from the active connections that the viewer may use, never from code;
 * `hasHiddenConnections` says that other active connections exist whose names the viewer does not see.
 */
final class PublicRepoLimitsData
{
    /**
     * `connectionsOff` is given for a thread: the text of why connections are off this turn, or null while they are on.
     *
     * @return array{repo: string, activeConnections: list<string>, hasHiddenConnections: bool, connectionsOff?: array{text: string}|null}
     */
    public static function for(string $repo, ?User $user, ?Thread $thread = null): array
    {
        $access = app(ConnectionAccess::class);
        $connections = Connection::query()->where('is_active', true)->orderBy('name')->get();
        $visible = $connections->filter(fn (Connection $connection): bool => $access->mayUse($user, $connection));

        $limits = [
            'repo' => $repo,
            'activeConnections' => array_values($visible->map(fn (Connection $connection): string => $connection->name)->all()),
            'hasHiddenConnections' => $visible->count() < $connections->count(),
        ];

        if ($thread !== null) {
            $gate = app(PublicRepoConnectionGate::class);
            $off = $gate->offReason($thread);
            $limits['connectionsOff'] = $off === null ? null : ['text' => $off['text']];

            // Other people's access is read in the background; the page shows connections off until it lands.
            if ($off !== null && $off['reason'] === ConnectionsOffReason::PersonWithoutWriteAccess) {
                $gate->warm($thread);
            }
        }

        return $limits;
    }
}
