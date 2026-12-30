<?php

namespace App\Http\Controllers\Threads\PullRequests;

use App\Exceptions\ThreadActionRefused;
use App\Http\Controllers\Controller;
use App\Models\Thread;
use App\Services\Threads\PullRequests\AskToFix;
use App\Services\Threads\PullRequests\MergeOrder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * A person's request to have Claude fix one repo's failing CI or merge conflicts.
 * It does not spend the repo's automatic retry budget.
 */
class AskToFixController extends Controller
{
    public function __invoke(Request $request, Thread $thread, int $repository, AskToFix $askToFix, MergeOrder $mergeOrder): JsonResponse
    {
        // A hidden thread answers exactly like a missing one.
        abort_unless(Gate::allows('view', $thread), 404);
        Gate::authorize('drive', $thread);

        try {
            // The thread that works on the pull request fixes it, also when the person asks from the main thread.
            $holderId = $mergeOrder->forMenu($thread)->firstWhere('id', $repository)->thread_id ?? $thread->id;
            $askToFix->request($holderId === $thread->id ? $thread : Thread::query()->withoutGlobalScopes()->findOrFail($holderId), $repository, $request->user());
        } catch (ModelNotFoundException) {
            abort(404);
        } catch (ThreadActionRefused $refused) {
            abort(409, $refused->getMessage());
        }

        return response()->json(['ok' => true], 202);
    }
}
