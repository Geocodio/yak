<?php

namespace App\Services\Threads;

use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;

/**
 * The person whose request the running turn serves. For a sub-thread this is the person who asked for it.
 */
class ActiveRequester
{
    public function for(Thread $thread): ?User
    {
        $run = ThreadTurns::activeTurn($thread);
        $person = $run === null ? null : TurnRequester::of($run)->user;

        if ($person !== null || ! $thread->isChild()) {
            return $person;
        }

        $starterId = YakTask::query()->withoutGlobalScopes()->where('thread_id', $thread->id)->oldest('id')->value('started_by_user_id');

        return $starterId === null ? null : User::query()->whereKey($starterId)->first();
    }
}
