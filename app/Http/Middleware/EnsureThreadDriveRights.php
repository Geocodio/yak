<?php

namespace App\Http\Middleware;

use App\Models\Thread;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Action routes on a thread: a person who cannot see it gets a 404. Anyone who
 * can see a thread may drive it, so the drive gate only refuses a viewer the policy denies.
 */
class EnsureThreadDriveRights
{
    public function handle(Request $request, Closure $next): Response
    {
        $thread = $request->route('thread');

        if ($thread instanceof Thread) {
            abort_unless(Gate::allows('view', $thread), 404);
            abort_unless(Gate::allows('drive', $thread), 403);
        }

        return $next($request);
    }
}
