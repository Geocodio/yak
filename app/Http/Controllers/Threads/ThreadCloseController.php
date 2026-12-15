<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Jobs\Threads\CloseThreadJob;
use App\Models\Thread;
use App\Services\Remote\ActionRuns;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ThreadCloseController extends Controller
{
    public const KIND = 'thread.close';

    public function __invoke(Request $request, Thread $thread): RedirectResponse
    {
        // A hidden thread answers exactly like a missing one.
        abort_unless(Gate::allows('view', $thread), 404);
        Gate::authorize('drive', $thread);

        // Closing from the sidebar list leaves the person on the page they are reading; closing from the thread's own page leaves it for the parent or home.
        $isOnThreadPage = str_contains(url()->previous(), $thread->public_id);
        $parent = $thread->parent_thread_id === null ? null : Thread::query()->withoutGlobalScopes()->find($thread->parent_thread_id);
        $redirectTo = ! $isOnThreadPage ? null : ($parent === null ? route('home') : route('threads.show', $parent));

        $run = ActionRuns::start($thread, self::KIND, $request->user());

        if ($run->wasRecentlyCreated) {
            CloseThreadJob::dispatch($run->id, $thread->id, $redirectTo);
        }

        return back();
    }
}
