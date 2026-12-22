<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadSharing;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ThreadClaimController extends Controller
{
    /**
     * Makes the signed-in person the owner of a thread that nobody owns. When a teammate was faster, it says who.
     */
    public function __invoke(Request $request, Thread $thread, ThreadSharing $sharing): RedirectResponse
    {
        // A hidden thread answers exactly like a missing one.
        abort_unless(Gate::allows('view', $thread), 404);

        $user = $request->user() ?? abort(401);
        $ownerId = $sharing->claim($thread, $user);

        return $ownerId === $user->id
            ? back()
            : back()->with('error', (User::query()->find($ownerId)->name ?? 'Somebody') . ' already claimed this thread.');
    }
}
