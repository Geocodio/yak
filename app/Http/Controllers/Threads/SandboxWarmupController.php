<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\WarmSandboxRequest;
use App\Services\Threads\WarmSandboxes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The new-thread composer asks for a warm sandbox after a pause in typing and renews it every 20 seconds; it releases
 * it when the text or the page goes. Used by the web app and the app API.
 */
class SandboxWarmupController extends Controller
{
    /** `off` tells the composer to stop asking; `refused` means no room now, so it asks again at the next renewal. */
    public function store(WarmSandboxRequest $request, WarmSandboxes $warmSandboxes): JsonResponse
    {
        if (! $warmSandboxes->isEnabled()) {
            return response()->json(['state' => 'off']);
        }

        $warmup = $warmSandboxes->request($request->user() ?? abort(401), $request->repository(), (string) $request->validated('holder'));

        return response()->json(['state' => $warmup?->state->value ?? 'refused']);
    }

    public function release(Request $request, WarmSandboxes $warmSandboxes): Response
    {
        $validated = $request->validate(['holder' => ['required', 'string', 'max:64']]);
        $warmSandboxes->release($request->user() ?? abort(401), $validated['holder']);

        return response()->noContent();
    }
}
