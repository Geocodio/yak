<?php

namespace App\Http\Controllers\Threads\PullRequests;

use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\MergeAllPullRequestsRequest;
use App\Http\Requests\Threads\MergePullRequestRequest;
use App\Http\Requests\Threads\RequestPullRequestReviewRequest;
use App\Http\Requests\Threads\UpdatePullRequestBranchRequest;
use App\Http\Resources\ActionRunData;
use App\Jobs\Threads\ChangePullRequestJob;
use App\Jobs\Threads\MergeAllPullRequestsJob;
use App\Jobs\Threads\MergePullRequestJob;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Remote\ActionRuns;
use App\Services\Threads\PullRequests\MergeOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The pull request actions of the PR menu. Each one starts an {@see ActionRun} and queues a job that talks to GitHub
 * with the person's own token; the request never calls GitHub. A second click joins the run that is pending.
 * Answers 202 with the run.
 */
class PullRequestActionsController extends Controller
{
    public function merge(MergePullRequestRequest $request, Thread $thread, int $row, MergeOrder $mergeOrder): JsonResponse
    {
        [$user, $pullRequest] = $this->start($request, $thread, $row, $mergeOrder);
        $method = $request->validated('method');
        $isBypass = $request->boolean('bypass');

        $run = ActionRuns::startAndDispatch(
            $thread,
            MergePullRequestJob::kindFor($pullRequest->id),
            $user,
            fn (ActionRun $run) => MergePullRequestJob::dispatch($run->id, $user->id, $pullRequest->id, (string) $request->validated('head_sha'), is_string($method) ? $method : null, $isBypass, $request->boolean('force'), $request->keepsOpen()),
        );

        return response()->json(ActionRunData::for($run), 202);
    }

    public function mergeAll(MergeAllPullRequestsRequest $request, Thread $thread, MergeOrder $mergeOrder): JsonResponse
    {
        abort_unless(Gate::allows('view', $thread), 404);
        Gate::authorize('drive', $thread);

        $user = $request->user() ?? abort(401);
        /** @var list<int> $openIds */
        $openIds = $mergeOrder->forThread($thread)->filter(fn (ThreadRepository $row): bool => $row->hasOpenPullRequest())->pluck('id')->all();
        /** @var array<int|string, string> $heads */
        $heads = $request->validated('heads');
        $givenIds = array_map('intval', array_keys($heads));
        abort_if($givenIds === [] || array_diff($givenIds, $openIds) !== [], 422, 'Send the head commit of open pull requests of this thread.');

        $method = $request->validated('method');
        $seen = array_combine(array_map('intval', array_keys($heads)), array_values($heads));

        $run = ActionRuns::startAndDispatch(
            $thread,
            MergeAllPullRequestsJob::KIND,
            $user,
            fn (ActionRun $run) => MergeAllPullRequestsJob::dispatch($run->id, $thread->id, $user->id, $seen, is_string($method) ? $method : null, $request->keepsOpen()),
        );

        return response()->json(ActionRunData::for($run), 202);
    }

    public function draft(Request $request, Thread $thread, int $row, MergeOrder $mergeOrder): JsonResponse
    {
        return $this->change($request, $thread, $row, $mergeOrder, 'draft');
    }

    public function ready(Request $request, Thread $thread, int $row, MergeOrder $mergeOrder): JsonResponse
    {
        return $this->change($request, $thread, $row, $mergeOrder, 'ready');
    }

    public function updateBranch(UpdatePullRequestBranchRequest $request, Thread $thread, int $row, MergeOrder $mergeOrder): JsonResponse
    {
        return $this->change($request, $thread, $row, $mergeOrder, 'update-branch', (string) $request->validated('head_sha'));
    }

    public function requestReview(RequestPullRequestReviewRequest $request, Thread $thread, int $row, MergeOrder $mergeOrder): JsonResponse
    {
        /** @var list<string> $reviewers */
        $reviewers = array_values($request->validated('reviewers', []));
        /** @var list<string> $removed */
        $removed = array_values($request->validated('removed', []));

        return $this->change($request, $thread, $row, $mergeOrder, 'request-review', null, $reviewers, $removed);
    }

    /**
     * @param  'draft'|'ready'|'update-branch'|'request-review'  $action
     * @param  list<string>  $reviewers
     * @param  list<string>  $removedReviewers
     */
    private function change(Request $request, Thread $thread, int $row, MergeOrder $mergeOrder, string $action, ?string $headSha = null, array $reviewers = [], array $removedReviewers = []): JsonResponse
    {
        [$user, $pullRequest] = $this->start($request, $thread, $row, $mergeOrder);

        $run = ActionRuns::startAndDispatch(
            $thread,
            ChangePullRequestJob::kindFor($action, $pullRequest->id),
            $user,
            fn (ActionRun $run) => ChangePullRequestJob::dispatch($run->id, $action, $user->id, $pullRequest->id, $headSha, $reviewers, $removedReviewers),
        );

        return response()->json(ActionRunData::for($run), 202);
    }

    /**
     * Anyone who can see the thread may start an action; GitHub accepts or refuses it under the person's own rights.
     *
     * @return array{0: User, 1: ThreadRepository}
     */
    private function start(Request $request, Thread $thread, int $row, MergeOrder $mergeOrder): array
    {
        // A hidden thread answers exactly like a missing one.
        abort_unless(Gate::allows('view', $thread), 404);
        Gate::authorize('drive', $thread);

        $pullRequest = $mergeOrder->forThread($thread)->first(fn (ThreadRepository $candidate): bool => $candidate->id === $row && $candidate->hasOpenPullRequest());
        abort_if($pullRequest === null, 404);

        return [$request->user() ?? abort(401), $pullRequest];
    }
}
