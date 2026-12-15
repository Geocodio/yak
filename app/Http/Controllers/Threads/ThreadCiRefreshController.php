<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Jobs\SyncThreadCiChecksJob;
use App\Models\Thread;
use Illuminate\Http\RedirectResponse;

/**
 * "Retry" on the checks card when GitHub could not be reached: queues a fresh read of the checks.
 */
class ThreadCiRefreshController extends Controller
{
    public function __invoke(Thread $thread): RedirectResponse
    {
        SyncThreadCiChecksJob::dispatch($thread->id);

        return back();
    }
}
