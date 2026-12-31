<?php

namespace App\Http\Controllers\Api\App\Threads;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Threads\ThreadPullRequestController;
use App\Http\Requests\Api\App\OpenAppPullRequestRequest;
use App\Http\Requests\Api\App\ReorderAppMergeOrderRequest;
use App\Http\Resources\ActionRunData;
use App\Jobs\Threads\MergeAllPullRequestsJob;
use App\Jobs\Threads\OpenThreadPullRequestJob;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Services\Remote\ActionRuns;
use App\Services\Threads\PullRequests\AskToFix;
use App\Services\Threads\PullRequests\CleanMergeCheck;
use App\Services\Threads\PullRequests\MergeOrder;
use App\Services\Threads\PullRequests\OpenPullRequest;
use App\Services\Threads\PullRequests\ThreadPullRequestsPanel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class PullRequestController extends Controller
{
    /**
     * 200 with `open` or `held` when a pull request exists or a co-owner holds it. Otherwise 202 with `opening` and the
     * run that wakes the sandbox, pushes the branch and starts the pull request in the background.
     */
    public function store(OpenAppPullRequestRequest $request, Thread $thread, OpenPullRequest $openPullRequest): JsonResponse
    {
        $user = $request->user() ?? abort(401);
        $acknowledged = $request->acknowledgedPrivatePublish();
        $openPullRequest->refuseBeforeQueueing($thread, $user, $acknowledged);

        $settled = $openPullRequest->settledState($thread);

        if ($settled !== null) {
            return response()->json(['status' => $settled]);
        }

        $run = ActionRuns::startAndDispatch($thread, ThreadPullRequestController::KIND, $user, fn (ActionRun $run) => OpenThreadPullRequestJob::dispatch($run->id, $thread->id, $user->id, $acknowledged));

        return response()->json(['status' => 'opening', 'run' => ActionRunData::for($run)], 202);
    }

    /**
     * The pull request panel: state, banner, one entry per pull request in merge order, and the repositories without one.
     */
    public function index(Request $request, Thread $thread, ThreadPullRequestsPanel $panel): JsonResponse
    {
        // A hidden thread answers exactly like a missing one.
        abort_unless(Gate::allows('view', $thread), 404);

        return response()->json($panel->build($thread, $request->user()));
    }

    /**
     * Saves the merge order; the same list twice leaves the same order.
     */
    public function order(ReorderAppMergeOrderRequest $request, Thread $thread, MergeOrder $mergeOrder): JsonResponse
    {
        /** @var list<int> $order */
        $order = array_map('intval', $request->validated('order'));
        $mergeOrder->set($thread, $order);

        return response()->json(['status' => 'updated']);
    }

    /**
     * Asks Yak to fix failing CI on one pull request, in the thread that works on it; a repeat does nothing more.
     */
    public function fix(Request $request, Thread $thread, int $repository, AskToFix $askToFix, MergeOrder $mergeOrder): JsonResponse
    {
        $askToFix->request($mergeOrder->threadOf($thread, $repository), $repository, $request->user());

        return response()->json(['status' => 'sent']);
    }

    /**
     * The desktop menu's Merge: merges the thread's open pull requests in merge order with the person's remembered
     * method, only when every one is clean (judged from stored facts). Anything else answers 409 with a reason and
     * merges nothing, so the app opens the thread. 202 `merging` with the run; the run's result says what merged.
     */
    public function merge(Request $request, Thread $thread, CleanMergeCheck $cleanMergeCheck): JsonResponse
    {
        $user = $request->user() ?? abort(401);
        $heads = $cleanMergeCheck->headShasOrRefuse($thread, $user);

        $run = ActionRuns::startAndDispatch($thread, MergeAllPullRequestsJob::KIND, $user, fn (ActionRun $run) => MergeAllPullRequestsJob::dispatch($run->id, $thread->id, $user->id, $heads, null));

        return response()->json(['status' => 'merging', 'run' => ActionRunData::for($run)], 202);
    }
}
