<?php

namespace App\Http\Controllers\Api\App\Tasks;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\App\RequestAppCoOwnerChangesRequest;
use App\Http\Resources\ActionRunData;
use App\Http\Resources\CoOwnerPanelData;
use App\Jobs\Threads\ApplyThreadCoOwnerDecisionJob;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadActionQueue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Decisions on the latest co-owner request of a task's conversation. Each answers 202 at once with the run that
 * applies it in the background: approve checks the write access and opens the pull request, which can take a minute.
 * The app follows the run (`run.status`: pending, done, failed) and reads the outcome from `run.result`.
 */
class CoOwnerDecisionController extends Controller
{
    public function __construct(private ThreadActionQueue $queue) {}

    public function approve(Request $request, YakTask $task): JsonResponse
    {
        return $this->decide($request, $task, 'approve', ApplyThreadCoOwnerDecisionJob::APPROVE);
    }

    public function requestChanges(RequestAppCoOwnerChangesRequest $request, YakTask $task): JsonResponse
    {
        return $this->decide($request, $task, 'request-changes', ApplyThreadCoOwnerDecisionJob::REQUEST_CHANGES, $request->validated('feedback'));
    }

    public function reject(Request $request, YakTask $task): JsonResponse
    {
        return $this->decide($request, $task, 'reject', ApplyThreadCoOwnerDecisionJob::REJECT);
    }

    public function withdraw(Request $request, YakTask $task): JsonResponse
    {
        return $this->decide($request, $task, 'withdraw', ApplyThreadCoOwnerDecisionJob::WITHDRAW);
    }

    private function decide(Request $request, YakTask $task, string $verb, string $action, ?string $feedback = null): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        CoOwnerPanelData::latestRequest($task) ?? abort(404);
        $run = $this->queue->decision($task->thread ?? $task, $user, $verb, $action, $feedback, $task->id);

        return response()->json(['status' => 'queued', 'run' => ActionRunData::for($run)], 202);
    }
}
