<?php

namespace App\Http\Resources\Redesign;

use App\Http\Controllers\Settings\GitHubAccountController;
use App\Models\Connection;
use App\Models\Thread;
use App\Models\ThreadConnectionRequest;
use App\Models\ThreadGitHubLinkRequest;
use App\Models\User;
use App\Services\Connections\ConnectionAccess;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Threads\ThreadAccess;

/**
 * Cards that ask a person to sign in to a connection, to allow a sensitive one, or to connect their GitHub account. The array shape is the source of truth for `ConnectionRequest` in `resources/js/types/redesign.ts`.
 *
 * @phpstan-type ConnectionRequest array{id: int, kind: 'sign_in'|'sensitive'|'github_link', connection: string, reason: ?string, personName: ?string, isForViewer: bool, canAllow: bool, canDecline: bool, whoCanAllow: ?string, othersCount: int, signInUrl: ?string}
 */
final class ThreadConnectionRequestsData
{
    /**
     * @return list<ConnectionRequest>
     */
    public static function for(Thread $thread, User $viewer): array
    {
        $requests = ThreadConnectionRequest::query()->where('thread_id', $thread->id)->where('state', 'open')->orderBy('id')->get();
        $linkRequests = ThreadGitHubLinkRequest::query()->where('thread_id', $thread->id)->where('state', 'open')->orderBy('id')->get();

        if ($requests->isEmpty() && $linkRequests->isEmpty()) {
            return [];
        }

        $requests->load('user');
        $linkRequests->load('user');
        $returnTo = route('threads.show', $thread, false);

        $cards = [];

        foreach ($requests as $request) {
            $cards[] = self::card($request, $thread, $viewer, $returnTo);
        }

        foreach ($linkRequests as $request) {
            $cards[] = self::gitHubLinkCard($request, $viewer, $returnTo);
        }

        return $cards;
    }

    /**
     * @return ConnectionRequest
     */
    private static function gitHubLinkCard(ThreadGitHubLinkRequest $request, User $viewer, string $returnTo): array
    {
        $isForViewer = $request->user_id === $viewer->id;

        return [
            'id' => $request->id,
            'kind' => 'github_link',
            'connection' => 'GitHub',
            'reason' => $request->reason,
            'personName' => $request->user?->name,
            'isForViewer' => $isForViewer,
            'canAllow' => false,
            'canDecline' => false,
            'whoCanAllow' => null,
            'othersCount' => 0,
            'signInUrl' => $isForViewer ? GitHubAccountController::connectUrl($returnTo) : null,
        ];
    }

    /**
     * @return ConnectionRequest
     */
    private static function card(ThreadConnectionRequest $request, Thread $thread, User $viewer, string $returnTo): array
    {
        $connection = Connection::withTrashed()->findOrFail($request->connection_id);
        $isSensitive = $request->kind === 'sensitive';
        $isForViewer = $request->kind === 'sign_in' && $request->user_id === $viewer->id;
        $sensitivity = app(ConnectionSensitivity::class);
        $canAllow = $isSensitive && $sensitivity->mayAnswer($viewer, $thread, $connection, true);

        return [
            'id' => $request->id,
            'kind' => $request->kind,
            'connection' => $connection->name,
            'reason' => null,
            'personName' => $request->user?->name,
            'isForViewer' => $isForViewer,
            'canAllow' => $canAllow,
            'canDecline' => $isSensitive && $sensitivity->mayAnswer($viewer, $thread, $connection, false),
            'whoCanAllow' => $isSensitive && ! $canAllow ? $sensitivity->whoCanAllow($viewer, $thread, $connection) : null,
            'othersCount' => $isSensitive ? self::othersWhoLoseAccess($thread, $connection, app(ConnectionAccess::class)) : 0,
            'signInUrl' => $isForViewer ? route('connections.sign-in', ['connection' => $connection, 'return' => $returnTo], false) : null,
        ];
    }

    private static function othersWhoLoseAccess(Thread $thread, Connection $connection, ConnectionAccess $access): int
    {
        return app(ThreadAccess::class)->peopleWhoCanSee($thread)->get()->reject(fn (User $person): bool => $access->isFor($person, $connection))->count();
    }
}
