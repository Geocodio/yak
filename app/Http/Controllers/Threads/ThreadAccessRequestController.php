<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Models\Thread;
use App\Models\ThreadAccessRequest;
use App\Models\User;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadAccessRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ThreadAccessRequestController extends Controller
{
    public function __construct(
        private readonly ThreadAccess $access,
        private readonly ThreadAccessRequests $accessRequests,
    ) {}

    /**
     * The page the person asked from, of the thread or of a file in it, answers with the state of the request, or opens when the person got access meanwhile.
     * A page that stays open, such as the start screen, asks for JSON and gets the state alone.
     */
    public function store(Request $request, string $threadId): RedirectResponse|JsonResponse
    {
        $thread = Thread::query()->withoutGlobalScopes()->where('public_id', $threadId)->firstOrFail();

        $user = $request->user() ?? abort(401);
        // The owner cannot let anyone into a repository, so the answer is the one of a thread that does not exist.
        abort_unless(app(RepositoryPeople::class)->canSeeThread($user, $thread), 404);
        $this->accessRequests->ask($user, $thread);

        if ($request->expectsJson()) {
            return response()->json(['request' => $this->accessRequests->stateFor($user, $thread)]);
        }

        return back(fallback: route('threads.show', $thread));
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
