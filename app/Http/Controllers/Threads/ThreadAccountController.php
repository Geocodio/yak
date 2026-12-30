<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\SwitchThreadAccountRequest;
use App\Jobs\Threads\SwitchThreadAccountJob;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Remote\ActionRuns;
use Illuminate\Http\RedirectResponse;

/**
 * Switches the Claude account a thread runs on.
 */
class ThreadAccountController extends Controller
{
    public function update(SwitchThreadAccountRequest $request, Thread $thread): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $accountId = $request->integer('claude_account_id');

        ActionRuns::startAndDispatch($thread, SwitchThreadAccountJob::KIND, $user, fn (ActionRun $run) => SwitchThreadAccountJob::dispatch($run->id, $thread->id, $accountId, $user->id), ['accountId' => $accountId]);

        return back();
    }
}
