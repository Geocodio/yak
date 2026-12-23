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
 * can shape such work, so there it reads only threads that hold nothing but work in that repo.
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
                ? self::holdsOnlyPublicWork($target, $callingThread->repo)
                : app(RepositoryPeople::class)->coversRepositories($callingRoot, $target));
        }

        if (! $access->canSee($person, $target)) {
            return false;
        }

        return $callingRoot === null
            || $access->peopleWhoCanSee($callingRoot)->whereNotIn('users.id', $access->peopleWhoCanSee($target)->select('users.id'))->doesntExist();
    }

    /**
     * Whether Yak knows of no private text in the thread, its sub-threads and the threads it continues: each one worked
     * only in this public repo under its limits, came from a request on the page or on GitHub, and used no tool that can
     * bring private text (a refused call counts too). An automation passes on what its runs read, and Yak does not see
     * what was read on a computer. A new source stays closed until it is listed here.
     */
    private static function holdsOnlyPublicWork(Thread $thread, string $repo): bool
    {
        $familyIds = app(ThreadRequesters::class)->familyIds($thread);

        return Thread::query()->withoutGlobalScopes()->whereKey($familyIds)
            ->where(fn (Builder $threads) => $threads
                ->where('has_public_repo_limits', false)
                ->orWhere('repo', '!=', $repo)
                ->orWhereHas('repositories', fn (Builder $repositories) => $repositories->where('repo', '!=', $repo))
                ->orWhereNotIn('source', [ThreadSource::Dashboard, ThreadSource::Github, ThreadSource::Stack])
                ->orWhereNotNull('automation_run_id')
                ->orWhereNotNull('started_by_run_id')
                ->orWhereHas('teleports'))
            ->doesntExist()
            && DB::table('thread_tool_calls')->whereIn('thread_id', $familyIds)->whereIn('tool', ['connection_call', 'find_threads', 'read_thread'])->doesntExist();
    }
}
