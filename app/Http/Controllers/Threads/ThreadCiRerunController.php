<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Jobs\Threads\RerunThreadCiChecksJob;
use App\Models\Thread;
use App\Services\Remote\ActionRuns;
use App\Services\Threads\ThreadTasks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * "Re-run failed checks": queues the work of asking GitHub to run the failed jobs of the branch's newest commit again.
 */
class ThreadCiRerunController extends Controller
{
    public const KIND = 'ci.rerun';

    public function __invoke(Request $request, Thread $thread): RedirectResponse
    {
        $task = ThreadTasks::head($thread);

        if (! $thread->isOpen() || $task?->branch_name === null || (int) config('yak.channels.github.installation_id') === 0) {
            return back()->with('error', 'This thread has no checks to re-run.');
        }

        $run = ActionRuns::start($thread, self::KIND, $request->user());

        if ($run->wasRecentlyCreated) {
            RerunThreadCiChecksJob::dispatch($run->id, $thread->id);
        }

        return back();
    }
}
