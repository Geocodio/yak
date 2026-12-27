<?php

namespace App\Mcp;

use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\ThreadAccess;
use Illuminate\Support\Facades\DB;

/**
 * The one rule for text of another thread: it is shown only when everybody who can see the calling thread can see it
 * too, so a result never carries text to somebody who could not open its source. Work that nobody asked for has no
 * person to check, so it reads only team threads of the repositories that it works in itself. In a public repo outsiders
 * can shape such work, so there it reads only threads that always had the limits and never read a connection or another thread.
 */
class ThreadReadAccess
{
    public static function mayRead(?User $person, ?Thread $callingThread, Thread $target): bool
    {
        $access = app(ThreadAccess::class);
        $callingRoot = $callingThread?->rootThread();

        if ($callingRoot !== null && ! app(ConnectionSensitivity::class)->mayCarryInto($callingRoot, $target)) {
            return false;
        }

        if ($person === null) {
            return $callingRoot !== null && ! $target->isPrivate() && ($callingThread->hasPublicRepoLimits()
                ? $target->rootThread()->hasPublicRepoLimits() && app(RepositoryPeople::class)->worksOnlyIn($target, $callingThread->repo) && ! self::mayHoldPrivateText($target)
                : app(RepositoryPeople::class)->coversRepositories($callingRoot, $target));
        }

        if (! $access->canSee($person, $target)) {
            return false;
        }

        return $callingRoot === null
            || $access->peopleWhoCanSee($callingRoot)->whereNotIn('users.id', $access->peopleWhoCanSee($target)->select('users.id'))->doesntExist();
    }

    /**
     * Whether private text can be in the thread's family: Claude used a tool there that can bring it in, also when the call
     * was refused, or Claude wrote the first message in another thread, whose text nobody checked.
     */
    private static function mayHoldPrivateText(Thread $thread): bool
    {
        $rootId = $thread->root_thread_id ?? $thread->id;

        return YakTask::query()->withoutGlobalScopes()->whereIn('thread_id', self::withContinuations($rootId))->where('context', 'like', '%"' . YakTask::STARTED_FROM_THREAD . '":%')->exists()
            || DB::table('thread_tool_calls')
                ->whereIn('tool', ['connection_call', 'find_threads', 'read_thread'])
                ->whereIn('thread_id', Thread::query()->withoutGlobalScopes()->whereKey($rootId)->orWhere('root_thread_id', $rootId)->select('id'))
                ->exists();
    }

    /**
     * The thread and every thread that goes on from it: `/clear` and a move take the first request, with its marker, to
     * the next thread, and its text stays behind in this one.
     *
     * @return list<int>
     */
    private static function withContinuations(int $threadId): array
    {
        $ids = [];

        for ($next = [$threadId]; $next !== []; $next = array_values(array_diff(Thread::query()->withoutGlobalScopes()->whereIn('continued_from_thread_id', $next)->pluck('id')->all(), $ids))) {
            $ids = [...$ids, ...$next];
        }

        return $ids;
    }
}
