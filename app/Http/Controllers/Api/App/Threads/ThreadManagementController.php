<?php

namespace App\Http\Controllers\Api\App\Threads;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\App\StarThreadRequest;
use App\Http\Resources\ActionRunData;
use App\Http\Resources\AppThreadListData;
use App\Http\Resources\ThreadActionRunsData;
use App\Jobs\Threads\CloseThreadJob;
use App\Jobs\Threads\DeleteThreadJob;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\ThreadStar;
use App\Services\Remote\ActionRuns;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Star, close and delete a thread: the web's actions, with the same visibility and drive rules.
 * Star answers with the thread's list row. Close and delete answer 202 with a run that does the slow work.
 */
class ThreadManagementController extends Controller
{
    public function star(StarThreadRequest $request, Thread $thread): JsonResponse
    {
        // A hidden thread answers exactly like a missing one.
        abort_unless(Gate::allows('view', $thread), 404);

        $user = $request->user() ?? abort(401);
        $attributes = ['user_id' => $user->id, 'thread_id' => $thread->id];

        if ($request->isStarred()) {
            ThreadStar::query()->createOrFirst($attributes);
        } else {
            ThreadStar::query()->where($attributes)->delete();
        }

        return $this->row($request, $thread);
    }

    /**
     * Answers 202 with the thread's list row and the run that saves the work and stops the sandbox; the thread closes when the run is done.
     */
    public function close(Request $request, Thread $thread): JsonResponse
    {
        $run = ActionRuns::start($thread, 'thread.close', $request->user() ?? abort(401));

        if ($run->wasRecentlyCreated) {
            CloseThreadJob::dispatch($run->id, $thread->id, null);
        }

        return $this->row($request, $thread->refresh(), $run);
    }

    /**
     * Answers 202 with status `deleting` and the run that removes the thread. The run belongs to the person, because the thread is gone when it ends.
     */
    public function destroy(Request $request, Thread $thread): JsonResponse
    {
        $user = $request->user() ?? abort(401);
        $run = ActionRuns::start($user, ThreadActionRunsData::deleteKind($thread), $user);

        if ($run->wasRecentlyCreated) {
            DeleteThreadJob::dispatch($run->id, $thread->id, null);
        }

        return response()->json(['id' => $thread->public_id, 'status' => 'deleting', 'run' => ActionRunData::for($run)], 202);
    }

    private function row(Request $request, Thread $thread, ?ActionRun $run = null): JsonResponse
    {
        $row = AppThreadListData::rowFor($request->user() ?? abort(401), $thread) ?? abort(404);

        return $run === null ? response()->json($row) : response()->json($row + ['run' => ActionRunData::for($run)], 202);
    }
}
