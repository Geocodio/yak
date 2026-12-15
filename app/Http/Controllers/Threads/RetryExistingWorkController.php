<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Jobs\Threads\ResolveExistingWorkJob;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\Remote\ActionRuns;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Asks GitHub again about the pull request or branch a new thread could not continue.
 */
class RetryExistingWorkController extends Controller
{
    public function __invoke(Request $request, Thread $thread): RedirectResponse
    {
        $failed = ActionRuns::latest($thread, ResolveExistingWorkJob::KIND);

        abort_unless($failed !== null && $failed->status !== 'done', 409);

        // A second click finds the run the first one started.
        if ($failed->status === 'pending' && ! $failed->isStale()) {
            return back();
        }

        $task = YakTask::query()->where('thread_id', $thread->id)->oldest('id')->firstOrFail();

        ActionRuns::startAndDispatch(
            $thread,
            ResolveExistingWorkJob::KIND,
            $request->user(),
            fn (ActionRun $run) => ResolveExistingWorkJob::dispatch($thread->id, $task->id, $run->id, $failed->result['pullRequest'] ?? null, $failed->result['branch'] ?? null),
            $failed->result ?? [],
        );

        return back();
    }
}
