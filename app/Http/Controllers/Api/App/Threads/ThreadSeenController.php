<?php

namespace App\Http\Controllers\Api\App\Threads;

use App\Http\Controllers\Controller;
use App\Models\Thread;
use App\Models\ThreadView;
use App\Services\Threads\ThreadIdeas;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class ThreadSeenController extends Controller
{
    public function __invoke(Request $request, Thread $thread, ThreadIdeas $ideas): Response
    {
        // A hidden thread answers exactly like a missing one.
        abort_unless(Gate::allows('view', $thread), 404);

        $user = $request->user() ?? abort(401);
        ThreadView::markSeen($user, $thread);
        $ideas->openedBy($thread, $user);

        return response()->noContent();
    }
}
