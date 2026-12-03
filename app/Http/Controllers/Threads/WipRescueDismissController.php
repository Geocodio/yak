<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Models\Thread;
use App\Services\Threads\ThreadAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class WipRescueDismissController extends Controller
{
    /**
     * Hides the notice that says where Yak saved commits that conflicted with the thread branch.
     */
    public function __invoke(Request $request, Thread $thread, ThreadAccess $access): RedirectResponse
    {
        abort_unless(Gate::allows('view', $thread), 404);

        if (! $access->canDrive($request->user(), $thread)) {
            return back()->with('error', 'You cannot change this thread.');
        }

        $thread->forceFill(['wip_rescue' => null])->save();

        return back();
    }
}
