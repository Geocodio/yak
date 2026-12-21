<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\ResetThreadSettingsRequest;
use App\Jobs\Threads\ResetThreadSettingsJob;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Services\Remote\ActionRuns;
use Illuminate\Http\RedirectResponse;

/**
 * "Reset settings": queues the work of taking the settings again from the default branch for a thread the settings
 * check stopped.
 */
class ThreadSettingsResetController extends Controller
{
    public const KIND = 'settings.reset';

    public function __invoke(ResetThreadSettingsRequest $request, Thread $thread): RedirectResponse
    {
        if (! $request->isStopped()) {
            return back()->with('error', 'The settings of this thread need no reset.');
        }

        $userId = (int) $request->user()?->id;
        ActionRuns::startAndDispatch($thread, self::KIND, $request->user(), fn (ActionRun $run) => ResetThreadSettingsJob::dispatch($run->id, $thread->id, $userId));

        return back();
    }
}
