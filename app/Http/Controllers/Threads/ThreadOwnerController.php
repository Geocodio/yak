<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\UpdateThreadOwnerRequest;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadSharing;
use Illuminate\Http\RedirectResponse;

class ThreadOwnerController extends Controller
{
    /**
     * Makes another person the owner of the thread and its sub-threads.
     */
    public function __invoke(UpdateThreadOwnerRequest $request, Thread $thread, ThreadSharing $sharing): RedirectResponse
    {
        $sharing->assignOwner($thread, $request->user() ?? abort(401), User::query()->findOrFail($request->integer('user_id')));

        return back();
    }
}
