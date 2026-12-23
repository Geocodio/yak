<?php

namespace App\Mcp;

use App\Enums\ThreadSource;
use App\Models\Thread;
use App\Models\User;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadRequesters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The one rule for text of another thread: it is shown only when everybody who can see the calling thread can see it
 * too, so a result never carries text to somebody who could not open its source. Work that nobody asked for has no
 * person to check, so it reads only team threads of the repositories that it works in itself. In a public repo outsiders
 * can shape such work, so there it reads only threads that always had the limits and got no text that Yak knows may be private.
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
     * Whether private text may have come into the thread, its sub-threads or a thread that it continues: Claude used a
     * tool that can bring it (a refused call counts too), an automation passed on what its runs read, or the
     * conversation was on a computer, where Yak does not see what was read.
     */
    private static function mayHoldPrivateText(Thread $thread): bool
    {
        $familyIds = app(ThreadRequesters::class)->familyIds($thread);

        return DB::table('thread_tool_calls')->whereIn('thread_id', $familyIds)->whereIn('tool', ['connection_call', 'find_threads', 'read_thread'])->exists()
            || Thread::query()->withoutGlobalScopes()->whereKey($familyIds)
                ->where(fn (Builder $threads) => $threads
                    ->whereIn('source', [ThreadSource::Automation, ThreadSource::Teleport])
                    ->orWhereNotNull('automation_run_id')
                    ->orWhereNotNull('started_by_run_id')
                    ->orWhereHas('teleports'))
                ->exists();
    }
}
