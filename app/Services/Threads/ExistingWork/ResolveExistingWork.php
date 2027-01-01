<?php

namespace App\Services\Threads\ExistingWork;

use App\DataTransferObjects\PendingExistingWork;
use App\Jobs\Threads\ResolveExistingWorkJob;
use App\Models\ActionRun;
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
        $task = YakTask::query()->where('thread_id', $thread->id)->firstOrFail();

        ActionRuns::startAndDispatch(
            $thread,
            ResolveExistingWorkJob::KIND,
            $by,
            fn (ActionRun $run) => ResolveExistingWorkJob::dispatch($thread->id, $task->id, $run->id, $continues->pullRequest, $continues->branch),
            ['pullRequest' => $continues->pullRequest, 'branch' => $continues->branch, 'isDefaultRequest' => PendingExistingWork::isDefaultRequest($continues->pullRequest, $task->description)],
        );
    }
}
