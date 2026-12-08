<?php

namespace App\Http\Controllers\Threads;

use App\Enums\DecisionChoice;
use App\Enums\DecisionPick;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Threads\Concerns\GuardsThreadActions;
use App\Http\Requests\Threads\ChooseThreadDecisionRequest;
use App\Http\Requests\Threads\PickThreadVariantRequest;
use App\Http\Requests\Threads\PreferThreadVariantRequest;
use App\Http\Requests\Threads\RaiseThreadDecisionRequest;
use App\Http\Requests\Threads\WithdrawThreadDecisionRequest;
use App\Http\Resources\ThreadDecisionData;
use App\Models\Thread;
use App\Models\ThreadDecision;
use App\Services\Threads\Decisions\ThreadDecisions;
use Illuminate\Http\JsonResponse;

/**
 * Decisions on the thread: a person holds a waiting request on a card, and anyone who can drive the thread answers it.
 */
class ThreadDecisionController extends Controller
{
    use GuardsThreadActions;

    public function store(RaiseThreadDecisionRequest $request, Thread $thread, ThreadDecisions $decisions): JsonResponse
    {
        $this->refuseClosed($thread);

        $decision = $decisions->raiseByHand($thread, $request->user() ?? abort(401), (int) $request->validated('request_id'), (string) $request->validated('reason'));

        return response()->json(['decision' => ThreadDecisionData::for($thread->refresh(), $decision)]);
    }

    public function choose(ChooseThreadDecisionRequest $request, Thread $thread, ThreadDecision $decision, ThreadDecisions $decisions): JsonResponse
    {
        $this->refuseClosed($thread);

        $settled = $decisions->choose($thread, $decision, $request->user() ?? abort(401), DecisionChoice::from((string) $request->validated('choice')));

        return response()->json(['decision' => ThreadDecisionData::for($thread->refresh(), $settled)]);
    }

    public function withdraw(WithdrawThreadDecisionRequest $request, Thread $thread, ThreadDecision $decision, ThreadDecisions $decisions): JsonResponse
    {
        $this->refuseClosed($thread);

        $withdrawn = $decisions->withdraw($thread, $decision, $request->user() ?? abort(401));

        return response()->json(['decision' => ThreadDecisionData::for($thread->refresh(), $withdrawn)]);
    }

    public function prefer(PreferThreadVariantRequest $request, Thread $thread, ThreadDecision $decision, ThreadDecisions $decisions): JsonResponse
    {
        $this->refuseClosed($thread);

        $variant = $request->validated('variant');
        $updated = $decisions->prefer($thread, $decision, $request->user() ?? abort(401), $variant === null ? null : (string) $variant);

        return response()->json(['decision' => ThreadDecisionData::for($thread->refresh(), $updated)]);
    }

    public function pick(PickThreadVariantRequest $request, Thread $thread, ThreadDecision $decision, ThreadDecisions $decisions): JsonResponse
    {
        $this->refuseClosed($thread);

        $text = $request->validated('text');
        $settled = $decisions->pick($thread, $decision, $request->user() ?? abort(401), DecisionPick::from((string) $request->validated('pick')), $text === null ? null : trim((string) $text));

        return response()->json(['decision' => ThreadDecisionData::for($thread->refresh(), $settled)]);
    }
}
