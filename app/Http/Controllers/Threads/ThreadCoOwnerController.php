<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Tasks\CoOwnerDecisionController;
use App\Http\Controllers\Threads\Concerns\RespondsToThreadActions;
use App\Http\Requests\Tasks\RequestCoOwnerChangesRequest;
use App\Http\Requests\Tasks\TagCoOwnerRequest;
use App\Http\Resources\EarlyWarningData;
use App\Jobs\Threads\AnswerThreadEarlyWarningJob;
use App\Jobs\Threads\ApplyThreadCoOwnerDecisionJob;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\ActionRuns;
use App\Services\Threads\ThreadActionQueue;
use App\Services\Threads\ThreadTasks;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The co-owner decisions and the early warning answer, driven from the thread. Each queues a job that runs the
 * co-owner services, so who may take a decision is decided there for the task route, the thread route and Slack
 * alike, and no GitHub or Slack call happens in the request.
 */
class ThreadCoOwnerController extends Controller
{
    use RespondsToThreadActions;

    public function approve(Request $request, Thread $thread): RedirectResponse
    {
        return $this->queueDecision($request, $thread, 'approve', ApplyThreadCoOwnerDecisionJob::APPROVE);
    }

    public function requestChanges(RequestCoOwnerChangesRequest $request, Thread $thread): RedirectResponse
    {
        return $this->queueDecision($request, $thread, 'request-changes', ApplyThreadCoOwnerDecisionJob::REQUEST_CHANGES, $request->string('feedback')->toString());
    }

    public function reject(Request $request, Thread $thread): RedirectResponse
    {
        return $this->queueDecision($request, $thread, 'reject', ApplyThreadCoOwnerDecisionJob::REJECT);
    }

    public function withdraw(Request $request, Thread $thread): RedirectResponse
    {
        return $this->queueDecision($request, $thread, 'withdraw', ApplyThreadCoOwnerDecisionJob::WITHDRAW);
    }

    public function checkAccess(Request $request, Thread $thread, CoOwnerDecisionController $decisions, GitHubWriteAccess $writeAccess): RedirectResponse
    {
        return $this->decide($thread, fn (YakTask $task): RedirectResponse => $decisions->checkAccess($request, $task, $writeAccess));
    }

    public function tag(TagCoOwnerRequest $request, Thread $thread): RedirectResponse
    {
        return $this->queueEarlyWarningAnswer($request, $thread, 'tag', AnswerThreadEarlyWarningJob::TAG, $request->integer('user_id'));
    }

    public function decline(Request $request, Thread $thread): RedirectResponse
    {
        return $this->queueEarlyWarningAnswer($request, $thread, 'decline', AnswerThreadEarlyWarningJob::DECLINE);
    }

    /**
     * The people the requester can tag, read in the background: the answer carries a state while the scan runs.
     */
    public function candidates(Request $request, Thread $thread): JsonResponse
    {
        $task = $this->taskFor($thread, isEarlyWarning: true);
        $viewer = $request->user() ?? abort(401);

        return response()->json(EarlyWarningData::candidatesRead($task->rootTask(), $viewer, $thread));
    }

    private function queueDecision(Request $request, Thread $thread, string $verb, string $action, ?string $feedback = null): RedirectResponse
    {
        $task = $this->taskFor($thread, isEarlyWarning: false);

        return $this->respond($thread, function () use ($request, $thread, $task, $verb, $action, $feedback): null {
            $this->refuseClosed($thread);
            $user = $request->user() ?? abort(401);
            ActionRuns::startAndDispatch($thread, ThreadActionQueue::personalKind('co-owner', $verb, $user->id, $task->id), $user, fn (ActionRun $run) => ApplyThreadCoOwnerDecisionJob::dispatch($run->id, $thread->id, $user->id, $action, $feedback));

            return null;
        });
    }

    private function queueEarlyWarningAnswer(Request $request, Thread $thread, string $verb, string $action, ?int $coOwnerUserId = null): RedirectResponse
    {
        $task = $this->taskFor($thread, isEarlyWarning: true);

        return $this->respond($thread, function () use ($request, $thread, $task, $verb, $action, $coOwnerUserId): null {
            $this->refuseClosed($thread);
            $user = $request->user() ?? abort(401);
            ActionRuns::startAndDispatch($thread, ThreadActionQueue::personalKind('early-warning', $verb, $user->id, $task->id), $user, fn (ActionRun $run) => AnswerThreadEarlyWarningJob::dispatch($run->id, $thread->id, $user->id, $action, $coOwnerUserId));

            return null;
        });
    }

    /**
     * @param  Closure(YakTask): RedirectResponse  $decision
     */
    private function decide(Thread $thread, Closure $decision, bool $isEarlyWarning = false): RedirectResponse
    {
        $task = $this->taskFor($thread, $isEarlyWarning);

        return $this->respond($thread, function () use ($thread, $task, $decision): RedirectResponse {
            $this->refuseClosed($thread);

            // The task controllers flash their outcome and redirect back; the flash is kept, the redirect goes to the thread.
            $decision($task);

            return redirect()->route('threads.show', $thread);
        });
    }

    /**
     * The task holding the latest co-owner request. The early warning comes before any request, so its answers fall back to the head task.
     */
    private function taskFor(Thread $thread, bool $isEarlyWarning): YakTask
    {
        $task = ThreadTasks::coOwnerTask($thread) ?? ($isEarlyWarning ? ThreadTasks::head($thread) : null);

        return $task ?? $this->nothingTo('decide');
    }
}
