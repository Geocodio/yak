<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\UpdateThreadDraftRequest;
use App\Models\Thread;
use App\Models\ThreadDraft;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Saves the reply the signed-in person is writing in a thread, for the web composer and the phone's composer alike.
 */
class ThreadDraftController extends Controller
{
    public function __invoke(UpdateThreadDraftRequest $request, Thread $thread): Response
    {
        // A hidden thread answers exactly like a missing one.
        abort_unless(Gate::allows('view', $thread), 404);

        ThreadDraft::put($request->user() ?? abort(401), $thread, (string) $request->validated('body'));

        return response()->noContent();
    }
}
