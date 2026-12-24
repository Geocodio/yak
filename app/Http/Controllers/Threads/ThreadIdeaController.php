<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\UpdateThreadIdeaRequest;
use App\Models\Thread;
use App\Services\Threads\ThreadIdeas;
use Illuminate\Http\RedirectResponse;

class ThreadIdeaController extends Controller
{
    /**
     * Lets an idea rest, opens one that rested, lets one go or brings it back.
     */
    public function __invoke(UpdateThreadIdeaRequest $request, Thread $thread, ThreadIdeas $ideas): RedirectResponse
    {
        match ($request->validated('action')) {
            'rest' => $ideas->rest($thread, $request->user() ?? abort(401), $request->validated('until'), $request->validated('timezone') ?? 'UTC'),
            'let_go' => $ideas->letGo($thread),
            'bring_back' => $ideas->bringBack($thread),
            default => $ideas->growAgain($thread),
        };

        return $request->validated('action') === 'open' ? redirect()->route('threads.show', $thread) : back();
    }
}
