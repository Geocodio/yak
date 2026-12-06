<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Threads\Concerns\RespondsToThreadActions;
use App\Http\Requests\Threads\ReorderThreadQueueRequest;
use App\Models\Thread;
use App\Services\Threads\ThreadQueue;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The thread's queue of waiting requests: anyone who can drive the thread resumes a paused queue or changes the
 * order, and the thread records who.
 */
class ThreadQueueController extends Controller
{
    use RespondsToThreadActions;

    public function resume(Request $request, Thread $thread, ThreadQueue $queue): RedirectResponse
    {
        return $this->respond($thread, function () use ($request, $thread, $queue): ?string {
            $this->refuseClosed($thread);
            $queue->resume($thread, $request->user() ?? abort(401));

            return null;
        });
    }

    public function order(ReorderThreadQueueRequest $request, Thread $thread, ThreadQueue $queue): RedirectResponse
    {
        return $this->respond($thread, function () use ($request, $thread, $queue): ?string {
            $this->refuseClosed($thread);
            $queue->reorder($thread, $request->user() ?? abort(401), array_values(array_map('intval', $request->validated('ids'))));

            return null;
        });
    }
}
