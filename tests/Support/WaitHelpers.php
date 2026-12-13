<?php

use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadWaits;

/** The reason why the thread needs this viewer, or null when it waits for nobody or for somebody else. */
function waitReason(Thread $thread, User $viewer): ?string
{
    $wait = ThreadWaits::for(collect([$thread]), $viewer)[$thread->id];

    return $wait !== null && $wait['isForViewer'] ? $wait['reason']->value : null;
}
