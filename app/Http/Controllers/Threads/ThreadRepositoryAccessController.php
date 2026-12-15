<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\ThreadRepositoryAccessRequest;
use App\Models\Thread;
use App\Services\Threads\Repos\RepositoryAccessRequests;
use Illuminate\Http\RedirectResponse;

/**
 * The actions on the card of a repository Yak cannot reach: ask the admins, check again.
 */
class ThreadRepositoryAccessController extends Controller
{
    public function ask(ThreadRepositoryAccessRequest $request, Thread $thread, RepositoryAccessRequests $requests): RedirectResponse
    {
        $requests->ask($thread, $request->user() ?? abort(403), $request->validated('repo'));

        return back();
    }

    public function check(ThreadRepositoryAccessRequest $request, Thread $thread, RepositoryAccessRequests $requests): RedirectResponse
    {
        $requests->check($thread, $request->validated('repo'));

        return back();
    }
}
