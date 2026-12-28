<?php

namespace App\Support;

use App\Http\Resources\ThreadUnavailableData;
use App\Models\Artifact;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\ThreadAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\ExceptionResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Replaces the bare 404 of a page with a Yak page for a signed-in person: 403
 * with a way to ask for access when the link leads to a private thread or to a
 * file in one, 404 for everything else. JSON calls, images, the client APIs and
 * the phone's embedded view keep the answer that does not tell the two apart.
 */
final class ThreadUnavailablePage
{
    public static function for(ExceptionResponse $response): ?Response
    {
        $request = $response->request;
        $user = $request->user();

        if ($response->statusCode() !== 404 || ! $user instanceof User || ! self::isPageVisit($request)) {
            return null;
        }

        $subject = match (true) {
            $request->routeIs('threads.show', 'threads.unknown', 'tasks.show') => 'thread',
            $request->routeIs('artifacts.viewer', 'artifacts.show', 'shared-files.show') => 'file',
            default => 'page',
        };

        // A frame inside a Yak page that shows a file must not show the whole app in it. The side panel does frame threads.
        if ($subject !== 'thread' && $request->header('Sec-Fetch-Dest') === 'iframe') {
            return null;
        }

        $thread = match ($subject) {
            'thread' => self::threadOfLink($request),
            'file' => self::threadOfFile($request),
            'page' => null,
        };

        if ($thread !== null && ! self::mayAskFor($user, $thread)) {
            $thread = null;
        }

        return $response->render('Threads/Unavailable', ThreadUnavailableData::for($user, $thread, $subject))
            ->withSharedData()
            ->toResponse($request)
            ->setStatusCode($thread === null ? 404 : 403);
    }

    /** Images, scripts and `fetch` calls accept anything but do not ask for HTML by name. The raw file is for frames and downloads. */
    private static function isPageVisit(Request $request): bool
    {
        return $request->isMethodSafe()
            && ! $request->expectsJson()
            && str_contains((string) $request->header('Accept'), 'text/html')
            && ! $request->routeIs('shared-files.raw')
            && ! $request->is('api/*', 'internal/*', 'app/embed/*')
            && Auth::getDefaultDriver() !== 'app-embed';
    }

    private static function threadOfLink(Request $request): ?Thread
    {
        return Thread::query()->withoutGlobalScopes()->where('public_id', self::publicId($request, 'thread'))->first();
    }

    /** The thread of a file that exists. A file that does not exist is missing, whoever asks. */
    private static function threadOfFile(Request $request): ?Thread
    {
        $route = $request->route();

        if ($request->routeIs('shared-files.show')) {
            $file = Artifact::query()->shared()->where('public_id', (string) $route?->originalParameter('publicId'))->first();
            $task = $file === null ? null : YakTask::query()->withoutGlobalScopes()->find($file->yak_task_id);
        } else {
            $task = YakTask::query()->withoutGlobalScopes()->where('public_id', self::publicId($request, 'task'))->first();

            if ($task?->artifacts()->where('filename', (string) $route?->originalParameter('filename'))->exists() !== true) {
                return null;
            }
        }

        return $task?->thread_id === null ? null : Thread::query()->withoutGlobalScopes()->find($task->thread_id);
    }

    /**
     * The public id in the link. A numeric id is a legacy link: it can be guessed by counting, so it never confirms that a
     * thread exists.
     */
    private static function publicId(Request $request, string $parameter): string
    {
        $id = (string) $request->route()?->originalParameter($parameter);

        return ctype_digit($id) ? '' : $id;
    }

    /**
     * Asking makes no sense for a person who has access already, nor for one who cannot open the thread's repository:
     * its owner could not let them in.
     */
    private static function mayAskFor(User $user, Thread $thread): bool
    {
        return app(RepositoryPeople::class)->canSeeThread($user, $thread) && ! app(ThreadAccess::class)->canSee($user, $thread);
    }
}
