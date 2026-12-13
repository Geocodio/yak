<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Models\Connection;
use App\Models\Thread;
use App\Models\ThreadConnectionRequest;
use App\Services\Connections\ConnectionAccess;
use App\Services\Connections\ConnectionSensitivity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ThreadConnectionRequestController extends Controller
{
    /**
     * A person answers the card of a sensitive connection. The second person to answer sees the first answer.
     */
    public function decide(Request $request, Thread $thread, ThreadConnectionRequest $connectionRequest, ConnectionSensitivity $sensitivity): RedirectResponse
    {
        $viewer = $request->user() ?? abort(401);
        $isAllowed = $request->validate(['allow' => ['required', 'boolean']])['allow'];

        abort_unless($connectionRequest->kind === 'sensitive', 404);
        abort_unless(app(ConnectionAccess::class)->mayUse($viewer, Connection::query()->findOrFail($connectionRequest->connection_id)), 403);

        $sensitivity->decide($connectionRequest, $viewer, (bool) $isAllowed);

        return back();
    }
}
