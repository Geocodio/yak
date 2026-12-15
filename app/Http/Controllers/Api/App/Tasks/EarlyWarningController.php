<?php

namespace App\Http\Controllers\Api\App\Tasks;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\App\TagAppCoOwnerRequest;
use App\Http\Resources\ActionRunData;
use App\Http\Resources\EarlyWarningData;
use App\Jobs\Threads\AnswerThreadEarlyWarningJob;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadActionQueue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The requester's answer to the early warning from the phone: tag a co-owner or decline to, and the people who can be tagged.
 * The answer is saved by a job; the request waits on neither GitHub nor Slack.
 */
class EarlyWarningController extends Controller
{
    public function __construct(private ThreadActionQueue $queue) {}

    /**
     * The people who can be tagged, read in the background: `state` says whether the scan is still running, `data` holds
     * the last result, and `candidates` and `isComplete` repeat it at the top level for apps that read the old shape.
     */
    public function candidates(Request $request, YakTask $task): JsonResponse
    {
        $viewer = $request->user() ?? abort(401);
        $fetched = EarlyWarningData::candidatesRead($task->rootTask(), $viewer, $task->thread);

        return response()->json([
            'candidates' => $fetched['data']['candidates'] ?? [],
            'isComplete' => $fetched['data']['isComplete'] ?? false,
        ] + $fetched);
    }

    public function tag(TagAppCoOwnerRequest $request, YakTask $task): JsonResponse
    {
        return $this->answer($request, $task, 'tag', AnswerThreadEarlyWarningJob::TAG, $request->integer('user_id'));
    }

    public function decline(Request $request, YakTask $task): JsonResponse
    {
        return $this->answer($request, $task, 'decline', AnswerThreadEarlyWarningJob::DECLINE);
    }

    /**
     * Answers 202 with the run that saves the answer. The requester check and the repeat rules run in that job.
     */
    private function answer(Request $request, YakTask $task, string $verb, string $action, ?int $coOwnerId = null): JsonResponse
    {
        $actor = $request->user() ?? abort(401);

        if ($coOwnerId !== null && ! User::query()->whereKey($coOwnerId)->exists()) {
            throw ValidationException::withMessages(['user_id' => 'The selected user id is invalid.']);
        }

        $run = $this->queue->earlyWarning($task->thread ?? $task, $actor, $verb, $action, $coOwnerId, $task->id);

        return response()->json(['status' => 'queued', 'run' => ActionRunData::for($run)], 202);
    }
}
