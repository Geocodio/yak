<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Jobs\Threads\SyncThreadBranchJob;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Services\Remote\ActionRuns;
use App\Services\Threads\ThreadTasks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * "Sync with main": queues the merge of the base branch into the thread's branch, which makes CI run again.
 */
class ThreadBranchSyncController extends Controller
{
    public function __invoke(Request $request, Thread $thread): RedirectResponse
    {
        if (! $thread->isOpen() || ThreadTasks::head($thread)?->branch_name === null || (int) config('yak.channels.github.installation_id') === 0) {
            return back()->with('error', 'This thread has no branch to sync.');
        }

        ActionRuns::startAndDispatch($thread, SyncThreadBranchJob::KIND, $request->user(), fn (ActionRun $run) => SyncThreadBranchJob::dispatch($run->id, $thread->id));

        return back();
    }
}
