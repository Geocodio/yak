<?php

namespace App\Http\Controllers\Api\App\Threads\Concerns;

use App\Http\Controllers\Threads\Concerns\GuardsThreadActions;
use App\Http\Resources\ActionRunData;
use App\Http\Resources\AppThreadData;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadTaskActions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The answers of the app's thread action routes: the status word the matching task route answers, with the refreshed thread show beside it.
 */
trait AnswersThreadActions
{
    use GuardsThreadActions;

    private function nothingTo(string $verb): never
    {
        throw ThreadTaskActions::nothingTo($verb);
    }

    private function answer(Request $request, Thread $thread, string $status, ?ActionRun $run = null): JsonResponse
    {
        /** @var User $viewer */
        $viewer = $request->user() ?? abort(401);
        $body = ['status' => $status] + AppThreadData::for($thread->fresh() ?? $thread, $viewer);

        return $run === null ? response()->json($body) : response()->json($body + ['run' => ActionRunData::for($run)], 202);
    }

    /**
     * A queued action answers 202 with status `queued`, the refreshed thread and the run the app follows to its end.
     */
    private function answerQueued(Request $request, Thread $thread, ActionRun $run): JsonResponse
    {
        return $this->answer($request, $thread, 'queued', $run);
    }
}
