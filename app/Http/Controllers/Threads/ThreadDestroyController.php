<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Http\Resources\ThreadActionRunsData;
use App\Jobs\Threads\DeleteThreadJob;
use App\Models\Thread;
use App\Services\Remote\ActionRuns;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ThreadDestroyController extends Controller
{
    public function __invoke(Request $request, Thread $thread): RedirectResponse
    {
        // A hidden thread answers exactly like a missing one.
        abort_unless(Gate::allows('view', $thread), 404);
        Gate::authorize('drive', $thread);

        $user = $request->user() ?? abort(401);
        $parent = $thread->parent_thread_id === null ? null : Thread::query()->withoutGlobalScopes()->find($thread->parent_thread_id);
        // Deleting from the sidebar list leaves the person on the page they are reading.
        $redirectTo = ! str_contains(url()->previous(), $thread->public_id) ? null : ($parent === null ? route('home') : route('threads.show', $parent));

        // The thread is gone when the job ends, so the run belongs to the person who asked.
        $run = ActionRuns::start($user, ThreadActionRunsData::deleteKind($thread), $user);

        if ($run->wasRecentlyCreated) {
            DeleteThreadJob::dispatch($run->id, $thread->id, $redirectTo);
        }

        return back();
    }
}
