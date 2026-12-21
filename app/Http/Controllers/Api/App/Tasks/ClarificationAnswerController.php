<?php

namespace App\Http\Controllers\Api\App\Tasks;

use App\Exceptions\ThreadActionRefused;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\App\StoreAppTaskClarificationAnswersRequest;
use App\Models\YakTask;
use App\Services\ClarificationAnswerSubmitter;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\ThreadLiveQuestions;
use Illuminate\Http\JsonResponse;

class ClarificationAnswerController extends Controller
{
    public function __invoke(StoreAppTaskClarificationAnswersRequest $request, YakTask $task, ClarificationAnswerSubmitter $submitter): JsonResponse
    {
        $submitted = $submitter->submit(
            $request->head(),
            $request->answers(),
            $request->validated('note'),
            (string) ($request->user()->name ?? 'Someone'),
            'app',
            $request->user(),
        );

        $head = $request->head();

        if (! $submitted && $head->thread !== null && ! ThreadLiveQuestions::mayReachClaude($head, $request->user())) {
            throw HoldAnswerers::refusal($head->thread, $request->user());
        }

        if (! $submitted) {
            throw ThreadActionRefused::because(ThreadActionRefused::QUESTION_CLOSED, 'These questions were already answered.');
        }

        return response()->json(['status' => 'sent']);
    }
}
