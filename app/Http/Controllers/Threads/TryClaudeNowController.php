<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Models\Thread;
use App\Services\Threads\RunnerRecovery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

/** Ends the wait of a turn for Claude's API: the thread driver tries again at once. */
class TryClaudeNowController extends Controller
{
    public function __invoke(Thread $thread, RunnerRecovery $recovery): RedirectResponse
    {
        abort_unless(Gate::allows('view', $thread), 404);

        $recovery->tryClaudeNow($thread);

        return back();
    }
}
