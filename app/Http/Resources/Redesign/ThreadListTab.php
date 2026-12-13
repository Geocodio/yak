<?php

namespace App\Http\Resources\Redesign;

use App\Enums\ThreadListFilter;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadList;

/**
 * The sidebar tab that holds an open thread for a viewer, so the list can follow the page. A sub-thread is listed under its main thread.
 */
final class ThreadListTab
{
    /**
     * @return 'mine'|'everyone'|'closed'
     */
    public static function for(Thread $thread, User $viewer): string
    {
        $root = $thread->rootThread();

        return match (true) {
            ! $root->isOpen() => ThreadListFilter::Closed->value,
            ThreadList::isMine($viewer, $root) => ThreadListFilter::Mine->value,
            default => ThreadListFilter::Everyone->value,
        };
    }
}
