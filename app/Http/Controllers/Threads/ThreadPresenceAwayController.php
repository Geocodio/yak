<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\ThreadPresenceAwayRequest;
use App\Models\Thread;
use App\Services\Push\ThreadPresence;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class ThreadPresenceAwayController extends Controller
{
    /**
     * A page that has been out of sight for a minute flags itself away; the person stays on the presence channel,
     * and only the "is viewing" check for notifications reads the flag.
     */
    public function __invoke(ThreadPresenceAwayRequest $request, Thread $thread, ThreadPresence $presence): Response
    {
        abort_unless(Gate::allows('view', $thread), 404);

        $presence->setAway($request->user() ?? abort(401), $thread, $request->boolean('away'));

        return response()->noContent();
    }
}
