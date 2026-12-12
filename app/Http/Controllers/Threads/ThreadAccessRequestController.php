<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Models\Thread;
use App\Models\ThreadAccessRequest;
use App\Models\User;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadAccessRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ThreadAccessRequestController extends Controller
{
    public function __construct(
        private readonly ThreadAccess $access,
        private readonly ThreadAccessRequests $accessRequests,
    ) {}

    /**
     * The thread's page answers with the state of the request, or with the thread when the person got access meanwhile.
     */
    public function store(Request $request, string $threadId): RedirectResponse
    {
        $thread = Thread::query()->withoutGlobalScopes()->where('public_id', $threadId)->firstOrFail();

        $this->accessRequests->ask($request->user() ?? abort(401), $thread);

        return redirect()->route('threads.show', $thread);
    }

    public function approve(Request $request, Thread $thread, ThreadAccessRequest $accessRequest): RedirectResponse
    {
        $this->accessRequests->approve($accessRequest, $this->owner($request, $thread, $accessRequest));

        return back();
    }

    public function decline(Request $request, Thread $thread, ThreadAccessRequest $accessRequest): RedirectResponse
    {
        $this->owner($request, $thread, $accessRequest);
        $this->accessRequests->decline($accessRequest);

        return back();
    }

    private function owner(Request $request, Thread $thread, ThreadAccessRequest $accessRequest): User
    {
        $user = $request->user() ?? abort(401);

        abort_unless($accessRequest->thread_id === ($thread->root_thread_id ?? $thread->id), 404);
        abort_unless($this->access->isOwner($user, $thread), 403);

        return $user;
    }
}
