<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Models\Artifact;
use App\Models\Thread;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadPageRevision;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ThreadSharedFileController extends Controller
{
    /**
     * Opens or closes one shared file to every signed-in user. The owner decides on a private thread,
     * any teammate who can drive on a team thread.
     */
    public function __invoke(Request $request, Thread $thread, string $sharedFile): JsonResponse
    {
        abort_unless(Gate::allows('view', $thread), 404);

        $file = Artifact::query()
            ->shared()
            ->whereIn('yak_task_id', $thread->tasks()->select('id'))
            ->where('public_id', $sharedFile)
            ->first();

        abort_if($file === null, 404);
        abort_unless(app(ThreadAccess::class)->canPublishFiles($request->user(), $thread), 403);

        $shared = $request->validate(['shared' => ['required', 'boolean']])['shared'];

        if ($shared) {
            app(ConnectionSensitivity::class)->assertMayShare($thread->rootThread(), null);
        }

        $file->update([
            'shared_with_team' => $shared,
            'shared_at' => $shared ? now() : null,
        ]);
        ThreadPageRevision::bump($thread->id);

        return response()->json(['id' => $file->public_id, 'sharedWithTeam' => $file->shared_with_team]);
    }
}
