<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Models\Thread;
use App\Services\Threads\ThreadReopener;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

class ThreadReopenController extends Controller
{
    public function __invoke(Thread $thread, ThreadReopener $reopener): RedirectResponse
    {
        // A hidden thread answers exactly like a missing one.
        abort_unless(Gate::allows('view', $thread), 404);
        Gate::authorize('drive', $thread);

        $refusal = $reopener->refusal($thread);

        abort_if($refusal !== null && ! $thread->isOpen(), 409, (string) $refusal);

        $reopener->reopen($thread);

        return back();
    }
}
