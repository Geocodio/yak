<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Jobs\Threads\ResolveExistingWorkJob;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\Remote\ActionRuns;
use App\Services\Threads\ThreadStarter;
use Illuminate\Http\RedirectResponse;

/**
 * Gives up on the pull request or branch a new thread could not continue and starts the thread as a fresh one on a new
 * branch, as if it had been started without it.
 */
class SkipExistingWorkController extends Controller
{
    public function __invoke(Thread $thread, ThreadStarter $starter): RedirectResponse
    {
        $failed = ActionRuns::latest($thread, ResolveExistingWorkJob::KIND);

        abort_unless($failed !== null && $failed->status === 'failed', 409);

        // The default request is about the pull request, so a new branch has nothing to do.
        abort_if(($failed->result['isDefaultRequest'] ?? false) === true, 409);

        $task = YakTask::query()->where('thread_id', $thread->id)->oldest('id')->firstOrFail();
        $failed->forceFill(['status' => 'done', 'message' => null, 'result' => [...($failed->result ?? []), 'isSkipped' => true], 'finished_at' => now()])->save();
        $failed->notifyAudience();

        $starter->launch($thread, $task);

        return back();
    }
}
