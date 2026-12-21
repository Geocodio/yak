<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\AcceptThreadSettingsRequest;
use App\Jobs\Threads\AcceptThreadSettingsJob;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Services\Remote\ActionRuns;
use App\Services\Threads\Holds\SettingsBaseline;
use Illuminate\Http\JsonResponse;

/**
 * "Accept change": queues the work of letting the thread go on with the settings change its settings check stopped it
 * for. A change that is no longer the one the person saw answers 409, and the page loads it again. One nobody may accept answers 422.
 */
class ThreadSettingsAcceptController extends Controller
{
    public const KIND = 'settings.accept';

    public function __invoke(AcceptThreadSettingsRequest $request, Thread $thread): JsonResponse
    {
        $hash = (string) $request->validated('hash');

        if (! $request->isStopped() || SettingsBaseline::stopHash($thread->settings_stop) !== $hash) {
            return response()->json(['message' => 'The settings changed again. Check the new change.'], 409);
        }

        $blockedReason = SettingsBaseline::acceptBlockedReason($thread);

        if ($blockedReason !== null) {
            return response()->json(['message' => SettingsBaseline::acceptBlockedMessage($blockedReason)], 422);
        }

        $userId = (int) $request->user()?->id;
        ActionRuns::startAndDispatch($thread, self::KIND, $request->user(), fn (ActionRun $run) => AcceptThreadSettingsJob::dispatch($run->id, $thread->id, $userId, $hash));

        return response()->json([], 202);
    }
}
