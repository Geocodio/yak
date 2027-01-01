<?php

namespace App\Http\Controllers\Threads;

use App\Exceptions\ThreadActionRefused;
use App\Http\Controllers\Controller;
use App\Models\Thread;
use App\Services\Sandboxes\LostServers;
use App\Services\Threads\ThreadAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class RebuildElsewhereController extends Controller
{
    public function __invoke(Request $request, Thread $thread, ThreadAccess $access, LostServers $lost): RedirectResponse
    {
        abort_unless(Gate::allows('view', $thread), 404);

        if (! $access->canDrive($request->user(), $thread)) {
            return back()->with('error', 'You cannot rebuild the sandbox of this thread.');
        }

        $holder = $thread->sandboxParent() ?? $thread;

        $isConfirmed = $request->boolean('loses_unpublished_work');

        if ($lost->holdsOnlyCopy($holder)) {
            if (! $lost->mayGiveUpOnlyCopy($holder, $request->user())) {
                return back()->with('error', LostServers::onlyOwnerSentence($holder));
            }

            if (! $isConfirmed) {
                return back()->with('error', LostServers::onlyCopyWarning($holder));
            }
        }

        try {
            $lost->startRebuild($thread, $request->user(), $isConfirmed);
        } catch (ThreadActionRefused $refused) {
            return back()->with('error', $refused->getMessage());
        }

        return back();
    }
}
