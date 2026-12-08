<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\StoreThreadCommentRequest;
use App\Models\Thread;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadComments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

class ThreadCommentController extends Controller
{
    /**
     * A comment is stored for the team and never reaches the message sender: it cannot start, steer or queue a turn.
     */
    public function store(StoreThreadCommentRequest $request, Thread $thread, ThreadComments $comments, ThreadAccess $access): RedirectResponse|JsonResponse
    {
        abort_unless(Gate::allows('view', $thread), 404);

        $user = $request->user() ?? abort(401);

        if (! $access->canDrive($user, $thread)) {
            $reason = 'You cannot send messages to this thread.';

            return $request->expectsJson() ? response()->json(['message' => $reason], 422) : back()->with('error', $reason);
        }

        $comments->add($thread, $user, (string) $request->validated('body'), $request->validated('send_key'));

        return $request->expectsJson() ? response()->json(['status' => 'sent']) : back()->with('success', 'Comment added.');
    }
}
