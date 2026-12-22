<?php

namespace App\Http\Controllers\Threads;

use App\Enums\ThreadBlockReason;
use App\Http\Controllers\Controller;
use App\Jobs\Threads\CheckThreadUsageLimitJob;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Services\Remote\ActionRuns;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * "Check again" on the usage limit notice.
 */
class ThreadUsageLimitCheckController extends Controller
{
    public function __invoke(Request $request, Thread $thread): RedirectResponse
    {
        if ($thread->blocked_reason === ThreadBlockReason::UsageLimit) {
            ActionRuns::startAndDispatch($thread, CheckThreadUsageLimitJob::KIND, $request->user(), fn (ActionRun $run) => CheckThreadUsageLimitJob::dispatch($run->id, $thread->id));
        }

        return back();
    }
}
