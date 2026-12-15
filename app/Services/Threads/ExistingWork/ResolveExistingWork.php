<?php

namespace App\Services\Threads\ExistingWork;

use App\DataTransferObjects\PendingExistingWork;
use App\Jobs\Threads\ResolveExistingWorkJob;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Remote\ActionRuns;

/**
 * Starts the run that checks, in a queued job, the pull request or branch a new thread continues.
 */
final class ResolveExistingWork
{
    public static function start(Thread $thread, PendingExistingWork $continues, ?User $by): void
    {
        $run = ActionRuns::start($thread, ResolveExistingWorkJob::KIND, $by);
        $run->forceFill(['result' => ['pullRequest' => $continues->pullRequest, 'branch' => $continues->branch]])->save();

        ResolveExistingWorkJob::dispatch($thread->id, (int) YakTask::query()->where('thread_id', $thread->id)->value('id'), $run->id, $continues->pullRequest, $continues->branch);
    }
}
