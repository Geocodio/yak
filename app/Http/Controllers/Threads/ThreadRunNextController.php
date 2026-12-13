<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Threads\Concerns\RespondsToThreadActions;
use App\Models\Thread;
use App\Services\Threads\WaitingPlace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * "Run next": anyone who can drive a thread that waits for a free place moves it to the front of the line. The
 * thread says who did it, and no other thread is stopped.
 */
class ThreadRunNextController extends Controller
{
    use RespondsToThreadActions;

    public function __invoke(Request $request, Thread $thread, WaitingPlace $line): RedirectResponse
    {
        return $this->respond($thread, function () use ($request, $thread, $line): ?string {
            $this->refuseClosed($thread);

            // A thread that does not wait any more shows its new state; there is nothing to refuse.
            $line->runNext($thread, $request->user() ?? abort(401));

            return null;
        });
    }
}
