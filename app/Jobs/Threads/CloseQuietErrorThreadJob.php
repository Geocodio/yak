<?php

namespace App\Jobs\Threads;

use App\Exceptions\ThreadActionRefused;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Services\Threads\ThreadFamilyWork;

/**
 * Closes one of the error threads that a person closed together. They did not look at each thread, so one that has work
 * again by now stays open.
 */
class CloseQuietErrorThreadJob extends CloseThreadJob
{
    protected function perform(ActionRun $run): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->findOrFail($this->threadId);
        $familyWork = app(ThreadFamilyWork::class);
        $reason = $familyWork->reasonToStayOpen($thread) ?? ($familyWork->isKeptOpenAfterMerge($thread) ? 'More work is planned.' : null);

        if ($reason !== null) {
            throw new ThreadActionRefused('has_work', $reason . ' The thread stays open.');
        }

        parent::perform($run);
    }
}
