<?php

namespace App\Jobs\Threads;

use App\Exceptions\ThreadActionRefused;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Services\Threads\ThreadFamilyWork;
use App\Services\Threads\ThreadList;

/**
 * Closes one of the error threads that a person closed together. They did not look at each thread, so one that has work
 * again by now, or that a teammate claimed, stays open.
 */
class CloseQuietErrorThreadJob extends CloseThreadJob
{
    protected function perform(ActionRun $run): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->findOrFail($this->threadId);
        $familyWork = app(ThreadFamilyWork::class);
        $reason = match (true) {
            $thread->owner_user_id !== null && $thread->owner_user_id !== $run->started_by_user_id => 'Somebody else claimed this thread.',
            $familyWork->isKeptOpenAfterMerge($thread) => 'More work is planned.',
            default => $familyWork->reasonToStayOpen($thread),
        };

        // The rule of the page itself, for all that can come up while the close waits, such as a held step or a paused turn.
        if ($reason === null && $thread->isOpen() && ($run->startedBy === null || ! ThreadList::hasNothingToMerge($thread, $run->startedBy))) {
            $reason = 'Something in it needs a look.';
        }

        if ($reason !== null) {
            throw new ThreadActionRefused('has_work', $reason . ' The thread stays open.');
        }

        parent::perform($run);
    }
}
