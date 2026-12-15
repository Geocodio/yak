<?php

namespace App\Mcp;

use App\Models\Thread;
use App\Models\User;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Threads\ThreadAccess;

/**
 * The one rule for text of another thread: a private thread is shown only when everybody who can see the calling
 * thread can see it too, so a result never carries text to somebody who could not open its source.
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

        if ($callingRoot === null) {
            return $target->isPrivate() ? $access->canSee($person, $target) : true;
        }

        if (! $target->isPrivate()) {
            return true;
        }

        return $person !== null
            && $access->canSee($person, $target)
            && $access->peopleWhoCanSee($callingRoot)->get()->every(fn (User $reader): bool => $access->canSee($reader, $target));
    }
}
