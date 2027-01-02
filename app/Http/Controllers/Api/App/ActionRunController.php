<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Http\Resources\ActionRunData;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\YakTask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ActionRunController extends Controller
{
    /**
     * The run a queued action answered with, so a client can see it end. Visible to the person who started it and to
     * anyone who may view the thread or the task it belongs to; every other run answers like a missing one.
     */
    public function show(Request $request, int $actionRun): JsonResponse
    {
        $user = $request->user() ?? abort(401);
        $run = ActionRun::query()->findOrFail($actionRun);
        $subject = $run->subject;
        $mayView = $run->started_by_user_id === $user->id
            // The visibility scope of a task leaves the subject null for a person who cannot open it.
            || $subject instanceof YakTask
            || ($subject instanceof Thread && Gate::forUser($user)->allows('view', $subject));

        abort_unless($mayView, 404);

        return response()->json(ActionRunData::for($run));
    }
}
