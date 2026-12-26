<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Models\Thread;
use App\Models\ThreadSnooze;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ThreadSnoozeController extends Controller
{
    /**
     * Puts the thread aside for the signed-in person until the given moment, or moves that moment.
     */
    public function store(Request $request, Thread $thread): RedirectResponse
    {
        $user = $this->viewer($request, $thread);
        // The list has a row for each open main thread only.
        abort_unless($thread->isRoot() && $thread->isOpen(), 422, 'Only an open main thread can be snoozed.');
        $validated = $request->validate(
            ['until' => ['required', 'date', 'after:now', 'before:+5 years']],
            ['until' => 'Pick a day after today, within five years.'],
        );

        ThreadSnooze::query()->updateOrCreate(
            ['user_id' => $user->id, 'thread_id' => $thread->id],
            ['snoozed_until' => CarbonImmutable::parse($validated['until'])->setTimezone((string) config('app.timezone'))],
        );

        return back();
    }

    public function destroy(Request $request, Thread $thread): RedirectResponse
    {
        ThreadSnooze::wake($this->viewer($request, $thread), $thread->id);

        return back();
    }

    private function viewer(Request $request, Thread $thread): User
    {
        // A hidden thread answers exactly like a missing one.
        abort_unless(Gate::allows('view', $thread), 404);

        return $request->user() ?? abort(401);
    }
}
