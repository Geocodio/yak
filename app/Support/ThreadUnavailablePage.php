<?php

namespace App\Support;

use App\Http\Resources\ThreadUnavailableData;
use App\Models\Thread;
use App\Models\User;
use App\Services\Repositories\RepositoryPeople;
use Inertia\ExceptionResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Replaces the bare 404 of a thread link with a Yak page for a signed-in
 * person: 403 with a way to ask for access when the thread is private, 404
 * when there is no such thread. Other routes, JSON calls and the phone's
 * embedded view keep the answer that does not tell the two apart.
 */
final class ThreadUnavailablePage
{
    public static function for(ExceptionResponse $response): ?Response
    {
        $request = $response->request;
        $user = $request->user();

        if ($response->statusCode() !== 404 || ! $request->routeIs('threads.show', 'threads.unknown', 'tasks.show') || $request->expectsJson() || ! $user instanceof User) {
            return null;
        }

        $thread = self::privateThread($user, (string) $request->route()?->originalParameter('thread'));

        return $response->render('Threads/Unavailable', ThreadUnavailableData::for($user, $thread))
            ->withSharedData()
            ->toResponse($request)
            ->setStatusCode($thread === null ? 404 : 403);
    }

    /**
     * A numeric id is a legacy link. It can be guessed by counting, so it never confirms that a thread exists. Neither
     * does a link to a thread in a repository that the person cannot open: its owner could not let them in.
     */
    private static function privateThread(User $user, string $publicId): ?Thread
    {
        $thread = ctype_digit($publicId) ? null : Thread::query()->withoutGlobalScopes()->where('public_id', $publicId)->first();

        return $thread !== null && app(RepositoryPeople::class)->canSeeThread($user, $thread) ? $thread : null;
    }
}
