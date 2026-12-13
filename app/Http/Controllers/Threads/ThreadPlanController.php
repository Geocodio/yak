<?php

namespace App\Http\Controllers\Threads;

use App\Exceptions\ThreadActionRefused;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Threads\Concerns\GuardsThreadActions;
use App\Http\Requests\Threads\UpdatePlanPartRequest;
use App\Models\Thread;
use App\Models\ThreadPlan;
use App\Models\User;
use App\Services\Plans\ThreadPlans;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The actions on the plan board of a main thread. Each one answers with the board as it is now: a second press
 * of Start, or a change to a part that started in the meantime, shows the new state and no error page.
 */
class ThreadPlanController extends Controller
{
    use GuardsThreadActions;

    public function start(Request $request, Thread $thread, ThreadPlans $plans): RedirectResponse
    {
        $plan = $this->planOf($thread);
        $plans->start($plan, $this->person($request));

        return back();
    }

    public function updatePart(UpdatePlanPartRequest $request, Thread $thread, string $key, ThreadPlans $plans): RedirectResponse
    {
        $plans->updatePart($this->planOf($thread), $key, $request->validated(), $this->person($request));

        return back();
    }

    public function destroyPart(Request $request, Thread $thread, string $key, ThreadPlans $plans): RedirectResponse
    {
        $plans->leaveOut($this->planOf($thread), $key, $this->person($request));

        return back();
    }

    public function retryPart(Request $request, Thread $thread, string $key, ThreadPlans $plans): RedirectResponse
    {
        $plans->retryPart($this->planOf($thread), $key, $this->person($request));

        return back();
    }

    private function planOf(Thread $thread): ThreadPlan
    {
        $this->refuseClosed($thread);
        abort_if($thread->isChild(), 404);

        return ThreadPlan::query()->where('thread_id', $thread->id)->first() ?? throw ThreadActionRefused::because('no_plan', 'This thread has no plan.');
    }

    private function person(Request $request): User
    {
        return $request->user() ?? abort(401);
    }
}
