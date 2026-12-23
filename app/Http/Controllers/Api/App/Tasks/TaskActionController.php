<?php

namespace App\Http\Controllers\Api\App\Tasks;

use App\DataTransferObjects\TaskActionOutcome;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\App\RerouteAppTaskRequest;
use App\Http\Resources\ActionRunData;
use App\Jobs\Threads\RunThreadTaskActionJob;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Tasks\TaskActions;
use App\Services\Threads\ThreadActionQueue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TaskActionController extends Controller
{
    /**
     * Retry may read GitHub to see whether CI can resume, so it answers 202 with the run that does it.
     */
    public function retry(Request $request, YakTask $task, ThreadActionQueue $queue): JsonResponse
    {
        return $this->queued($request, $task, $queue, 'task.retry', RunThreadTaskActionJob::RETRY_TASK);
    }

    public function cancel(Request $request, YakTask $task, TaskActions $actions): JsonResponse
    {
        /** @var User $canceller */
        $canceller = $request->user();

        return $this->status($actions->cancel($task, $canceller));
    }

    /**
     * Re-running a review reads the pull request on GitHub, so it answers 202 with the run that does it.
     */
    public function rerunReview(Request $request, YakTask $task, ThreadActionQueue $queue): JsonResponse
    {
        return $this->queued($request, $task, $queue, 'task.rerun-review', RunThreadTaskActionJob::RERUN_REVIEW);
    }

    public function retryRender(YakTask $task, TaskActions $actions): JsonResponse
    {
        return $this->status($actions->retryRender($task));
    }

    public function reroute(RerouteAppTaskRequest $request, YakTask $task, TaskActions $actions): JsonResponse
    {
        return $this->status($actions->reroute($task, $request->validated('repo'), $request->user()));
    }

    private function queued(Request $request, YakTask $task, ThreadActionQueue $queue, string $kind, string $action): JsonResponse
    {
        $run = $queue->taskAction($task->thread ?? $task, $request->user() ?? abort(401), $kind, $action, $task->id);

        return response()->json(['status' => 'queued', 'run' => ActionRunData::for($run)], 202);
    }

    private function status(TaskActionOutcome $outcome): JsonResponse
    {
        return response()->json(['status' => $outcome->status]);
    }
}
