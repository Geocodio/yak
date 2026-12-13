<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\UpdateChecklistItemRequest;
use App\Models\Thread;
use App\Services\Plans\PlanChecklist;
use Illuminate\Http\RedirectResponse;

/**
 * Ticks or clears one box of the checklist; the thread says who did it.
 */
class ThreadChecklistController extends Controller
{
    public function update(UpdateChecklistItemRequest $request, Thread $thread, int $position, PlanChecklist $checklist): RedirectResponse
    {
        abort_if($thread->isChild(), 404);

        $checklist->tick($thread, $position, (bool) $request->validated('done'), $request->user() ?? abort(401));

        return back();
    }
}
