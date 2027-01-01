<?php

namespace App\Http\Controllers;

use App\Http\Requests\Sandboxes\UpdateServerSettingsRequest;
use App\Jobs\Threads\HandOutSandboxPlacesJob;
use App\Services\Sandboxes\SandboxServers;
use Illuminate\Http\RedirectResponse;

/**
 * What runs on a runner server: threads or not, and its limits.
 */
class ServerSettingsController extends Controller
{
    public function __invoke(UpdateServerSettingsRequest $request, SandboxServers $servers, string $server): RedirectResponse
    {
        $row = $servers->runner($server) ?? abort(404);
        $row->update($request->validated());
        // A higher limit can have a place for a thread that waits.
        HandOutSandboxPlacesJob::dispatch();

        return back();
    }
}
