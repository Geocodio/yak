<?php

namespace App\Http\Resources;

use App\Enums\ConnectionsOffReason;
use App\Models\Connection;
use App\Models\Thread;
use App\Models\User;
use App\Services\Connections\ConnectionAccess;
use App\Services\Connections\ThreadConnections;
use App\Services\Threads\PublicRepos\PublicRepoConnectionGate;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Str;

/**
 * What the settings of a public repo say about the limits: the repo and the connections that are active now, which
 * the limits switch off. The names come from the active connections that the viewer may use, never from code;
 * `hasHiddenConnections` says that other active connections exist whose names the viewer does not see.
 */
final class PublicRepoLimitsData
{
    /**
     * `connectionsOff` is given for a thread: the text of why connections are off this turn, or null while they are on.
     * `isSentryOn` says that Sentry stays on. `connectionsSwitch` is given for a thread that a person can turn them on in:
     * who did, whether they wait for the next turn, and whether the viewer may press the button.
     *
     * @return array{repo: string, activeConnections: list<string>, hasHiddenConnections: bool, connectionsOff?: array{text: string, isSentryOn: bool}|null, connectionsSwitch?: array{turnedOnBy: string|null, isFromNextTurn: bool, canPress: bool}|null}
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
            // An access that is not read yet says nothing about the person, and the turn asks GitHub itself.
            $off = $gate->offReason($thread, passesUnread: true);
            // Before the first run there is no turn whose sender could close the gate.
            $isBeforeFirstTurn = $off !== null && $off['reason'] === ConnectionsOffReason::TurnNotFromPerson && ! $thread->runs()->exists();
            $isSentryOn = $off !== null && app(ThreadConnections::class)->isOnlySentryOn($thread);
            $limits['connectionsOff'] = $off === null || $isBeforeFirstTurn ? null : ['text' => $off['text'], 'isSentryOn' => $isSentryOn];
            $limits['connectionsSwitch'] = $gate->hasSwitch($thread) ? self::switch($thread, $user, $off['reason'] ?? null) : null;

            // Other people's access is read in the background; the page shows the line once it says no.
            if ($off === null || $isSentryOn || $off['reason'] === ConnectionsOffReason::PersonWithoutWriteAccess) {
                $gate->warm($thread);
            }
        }

        return $limits;
    }

    /** A runner keeps the connection tools it started with, so a turn that runs already does not get the ones that were turned on since. */
    private static function runsWithOtherTools(Thread $thread): bool
    {
        return $thread->runner_connections_fingerprint !== null
            && ThreadTurns::runningTurn($thread) !== null
            && $thread->runner_connections_fingerprint !== app(ThreadConnections::class)->fingerprint($thread);
    }

    /** @return array{turnedOnBy: string|null, isFromNextTurn: bool, canPress: bool} */
    private static function switch(Thread $thread, ?User $user, ?ConnectionsOffReason $reason): array
    {
        $person = $thread->connectionsTurnedOnBy;

        return [
            'turnedOnBy' => $person === null ? null : Str::before($person->name, ' '),
            'isFromNextTurn' => $person !== null && ($reason === ConnectionsOffReason::TurnNotFromPerson || ($reason === null && self::runsWithOtherTools($thread))),
            'canPress' => $user !== null && app(ThreadAccess::class)->canDrive($user, $thread) && ($person !== null || app(PublicRepoConnectionGate::class)->mayTurnOn($thread, $user)),
        ];
    }
}
