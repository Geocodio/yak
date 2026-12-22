<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Models\Thread;
use App\Services\Threads\PublicRepos\PublicRepoConnectionGate;
use App\Services\Threads\ThreadPageRevision;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Turns the connections of a public-repo thread that was started from outside on and off.
 */
class ThreadConnectionSwitchController extends Controller
{
    public function store(Request $request, Thread $thread, PublicRepoConnectionGate $gate): RedirectResponse
    {
        $person = $request->user() ?? abort(401);

        abort_unless($gate->hasSwitch($thread), 404);

        if (! $gate->mayTurnOn($thread, $person)) {
            return back()->with('error', 'Yak could not confirm your write access to this repo. Try again in a moment.');
        }

        $thread->forceFill(['connections_turned_on_by_user_id' => $person->id])->save();
        ThreadPageRevision::bump($thread->id);

        return back();
    }

    public function destroy(Thread $thread, PublicRepoConnectionGate $gate): RedirectResponse
    {
        abort_unless($gate->hasSwitch($thread), 404);

        $thread->forceFill(['connections_turned_on_by_user_id' => null])->save();
        ThreadPageRevision::bump($thread->id);

        return back();
    }
}
