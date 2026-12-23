<?php

namespace App\Mcp;

use App\Models\Thread;
use App\Models\User;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\ThreadAccess;

/**
 * The one rule for text of another thread: it is shown only when everybody who can see the calling thread can see it
 * too, so a result never carries text to somebody who could not open its source. Work that nobody asked for has no
 * person to check, so it reads only team threads of the repositories that it works in itself. In a public repo outsiders
 * can shape such work, so there it reads only threads that never had private access.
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
                ? $target->rootThread()->hasPublicRepoLimits() && app(RepositoryPeople::class)->worksOnlyIn($target, $callingThread->repo)
                : app(RepositoryPeople::class)->coversRepositories($callingRoot, $target));
        }

        if (! $access->canSee($person, $target)) {
            return false;
        }

        return $callingRoot === null
            || $access->peopleWhoCanSee($callingRoot)->whereNotIn('users.id', $access->peopleWhoCanSee($target)->select('users.id'))->doesntExist();
    }
}
