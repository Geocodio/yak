<?php

namespace App\Http\Resources\Redesign;

use App\Models\Connection;
use App\Models\Thread;
use App\Models\ThreadConnectionRequest;
use App\Models\User;
use App\Services\Connections\ConnectionAccess;
use App\Services\Threads\ThreadAccess;

/**
 * Cards that ask a person to sign in to a connection, or to allow a sensitive one. The array shape is the source of truth for `ConnectionRequest` in `resources/js/types/redesign.ts`.
 *
 * @phpstan-type ConnectionRequest array{id: int, kind: 'sign_in'|'sensitive', connection: string, personName: ?string, isForViewer: bool, canDecide: bool, othersCount: int, signInUrl: ?string}
 */
final class ThreadConnectionRequestsData
{
    /**
     * @return list<ConnectionRequest>
     */
    public static function for(Thread $thread, User $viewer): array
    {
        $requests = ThreadConnectionRequest::query()->where('thread_id', $thread->id)->where('state', 'open')->orderBy('id')->get();

        if ($requests->isEmpty()) {
            return [];
        }

        $requests->load('user');
        $canDrive = app(ThreadAccess::class)->canDrive($viewer, $thread);
        $returnTo = route('threads.show', $thread, false);

        $cards = [];

        foreach ($requests as $request) {
            $cards[] = self::card($request, $thread, $viewer, $canDrive, $returnTo);
        }

        return $cards;
    }

    /**
     * @return ConnectionRequest
     */
    private static function card(ThreadConnectionRequest $request, Thread $thread, User $viewer, bool $canDrive, string $returnTo): array
    {
        $connection = Connection::query()->findOrFail($request->connection_id);
        $isSensitive = $request->kind === 'sensitive';
        $isForViewer = $request->kind === 'sign_in' && $request->user_id === $viewer->id;

        return [
            'id' => $request->id,
            'kind' => $request->kind,
            'connection' => $connection->name,
            'personName' => $request->user?->name,
            'isForViewer' => $isForViewer,
            'canDecide' => $isSensitive && $canDrive && app(ConnectionAccess::class)->mayUse($viewer, $connection),
            'othersCount' => $isSensitive ? self::othersWhoLoseAccess($thread, $connection, app(ConnectionAccess::class)) : 0,
            'signInUrl' => $isForViewer ? route('connections.sign-in', ['connection' => $connection, 'return' => $returnTo], false) : null,
        ];
    }

    private static function othersWhoLoseAccess(Thread $thread, Connection $connection, ConnectionAccess $access): int
    {
        return app(ThreadAccess::class)->peopleWhoCanSee($thread)->get()->reject(fn (User $person): bool => $access->mayUse($person, $connection))->count();
    }
}
