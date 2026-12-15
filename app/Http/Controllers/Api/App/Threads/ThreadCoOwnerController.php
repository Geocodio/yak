<?php

namespace App\Http\Controllers\Api\App\Threads;

use App\Http\Controllers\Api\App\Tasks\EarlyWarningController;
use App\Http\Controllers\Api\App\Threads\Concerns\AnswersThreadActions;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\App\RequestAppCoOwnerChangesRequest;
use App\Http\Requests\Api\App\TagAppCoOwnerRequest;
use App\Jobs\Threads\AnswerThreadEarlyWarningJob;
use App\Jobs\Threads\ApplyThreadCoOwnerDecisionJob;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Threads\ThreadActionQueue;
use App\Services\Threads\ThreadTasks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The co-owner decisions and the early warning answer, driven from the thread. The app task controllers run them, so who may take each decision is decided in the co-owner services for the task route and the thread route alike.
 */
class ThreadCoOwnerController extends Controller
{
    use AnswersThreadActions;

    public function __construct(private readonly ThreadActionQueue $queue) {}

    public function approve(Request $request, Thread $thread): JsonResponse
    {
        return $this->decide($request, $thread, 'approve', ApplyThreadCoOwnerDecisionJob::APPROVE);
    }

    public function requestChanges(RequestAppCoOwnerChangesRequest $request, Thread $thread): JsonResponse
    {
        return $this->decide($request, $thread, 'request-changes', ApplyThreadCoOwnerDecisionJob::REQUEST_CHANGES, $request->validated('feedback'));
    }

    public function reject(Request $request, Thread $thread): JsonResponse
    {
        return $this->decide($request, $thread, 'reject', ApplyThreadCoOwnerDecisionJob::REJECT);
    }

    public function withdraw(Request $request, Thread $thread): JsonResponse
    {
        return $this->decide($request, $thread, 'withdraw', ApplyThreadCoOwnerDecisionJob::WITHDRAW);
    }

    public function checkAccess(Request $request, Thread $thread, GitHubWriteAccess $writeAccess): JsonResponse
    {
        $coOwnerRequest = ThreadTasks::coOwnerRequest($thread) ?? $this->nothingTo('decide');

        $this->refuseClosed($thread);
        $writeAccess->forget($coOwnerRequest->repository, $request->user() ?? abort(401));

        return $this->answer($request, $thread, 'checked');
    }

    public function tag(TagAppCoOwnerRequest $request, Thread $thread): JsonResponse
    {
        return $this->answerEarlyWarning($request, $thread, 'tag', AnswerThreadEarlyWarningJob::TAG, $request->integer('user_id'));
    }

    public function decline(Request $request, Thread $thread): JsonResponse
    {
        return $this->answerEarlyWarning($request, $thread, 'decline', AnswerThreadEarlyWarningJob::DECLINE);
    }

    public function candidates(Request $request, Thread $thread, EarlyWarningController $warning): JsonResponse
    {
        $this->taskFor($thread, isEarlyWarning: true);

        return $warning->candidates($request, ThreadTasks::coOwnerTask($thread) ?? ThreadTasks::head($thread) ?? $this->nothingTo('decide'));
    }

    private function decide(Request $request, Thread $thread, string $verb, string $action, ?string $feedback = null): JsonResponse
    {
        $this->taskFor($thread, isEarlyWarning: false);
        $this->refuseClosed($thread);

        return $this->answerQueued($request, $thread, $this->queue->decision($thread, $request->user() ?? abort(401), $verb, $action, $feedback));
    }

    private function answerEarlyWarning(Request $request, Thread $thread, string $verb, string $action, ?int $coOwnerId = null): JsonResponse
    {
        $this->taskFor($thread, isEarlyWarning: true);
        $this->refuseClosed($thread);

        return $this->answerQueued($request, $thread, $this->queue->earlyWarning($thread, $request->user() ?? abort(401), $verb, $action, $coOwnerId));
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
