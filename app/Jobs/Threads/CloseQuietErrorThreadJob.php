<?php

namespace App\Jobs\Threads;

use App\Exceptions\ThreadActionRefused;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Services\Threads\ThreadFamilyWork;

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

        if ($reason !== null) {
            throw new ThreadActionRefused('has_work', $reason . ' The thread stays open.');
        }

        parent::perform($run);
    }
}
