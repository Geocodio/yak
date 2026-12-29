<?php

namespace App\Mcp;

use App\Models\ProjectMove;
use App\Models\Thread;
use App\Models\User;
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
     * was refused, or Claude wrote the first message in another thread, whose text nobody checked, or the thread is or was in
     * a project, whose text threads of private repositories write.
     */
    public static function mayHoldPrivateText(Thread $thread): bool
    {
        $rootId = $thread->root_thread_id ?? $thread->id;

        return $thread->rootThread()->holds_text_of_another_thread
            || $thread->rootThread()->project_id !== null
            || ProjectMove::query()->where('thread_id', $rootId)->exists()
            || DB::table('thread_tool_calls')
                ->whereIn('tool', ['connection_call', 'find_threads', 'read_thread'])
                ->whereIn('thread_id', Thread::query()->withoutGlobalScopes()->whereKey($rootId)->orWhere('root_thread_id', $rootId)->select('id'))
                ->exists();
    }

    /**
     * Whether a thread that goes on from this one takes private text along: its title and requests move on, and a thread
     * that worked without the limits of a public repo wrote them for the people of a private one. A request that still
     * waits for its repository comes from no private repository.
     */
    public static function passesOnPrivateText(Thread $earlier): bool
    {
        return self::mayHoldPrivateText($earlier)
            || ($earlier->hasRepository() && ! ($earlier->hasPublicRepoLimits() && $earlier->rootThread()->hasPublicRepoLimits()));
    }
}
