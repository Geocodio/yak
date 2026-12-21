<?php

namespace App\Http\Controllers\Api\App\Threads;

use App\Exceptions\ThreadActionRefused;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\App\StoreThreadClarificationAnswersRequest;
use App\Models\Thread;
use App\Services\ClarificationAnswerSubmitter;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\ThreadLiveQuestions;
use Illuminate\Http\JsonResponse;

class ClarificationAnswerController extends Controller
{
    public function __invoke(StoreThreadClarificationAnswersRequest $request, Thread $thread, ClarificationAnswerSubmitter $submitter): JsonResponse
    {
        $answeredBy = (string) ($request->user()->name ?? 'Someone');
        $submitted = match (true) {
            $request->wantsToCancel() => $submitter->cancel($request->head(), $answeredBy, 'app', $request->user()),
            $request->wantsClaudeToDecide() => $submitter->decide($request->head(), $answeredBy, 'app', $request->user()),
            default => $submitter->submit($request->head(), $request->answers(), $request->validated('note'), $answeredBy, 'app', $request->user()),
        };

        if (! $submitted && ! $request->wantsToCancel() && ! ThreadLiveQuestions::mayReachClaude($request->head(), $request->user())) {
            throw HoldAnswerers::refusal($thread, $request->user());
        }

        if (! $submitted) {
            throw ThreadActionRefused::because(ThreadActionRefused::QUESTION_CLOSED, StoreThreadClarificationAnswersRequest::CLOSED_SENTENCE);
        }

        return response()->json(['status' => 'sent']);
    }
}
