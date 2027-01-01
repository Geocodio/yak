<?php

namespace App\Http\Controllers;

use App\Services\Sandboxes\SandboxServers;
use App\Services\Sandboxes\ServerDrain;
use Illuminate\Http\RedirectResponse;

/**
 * "Drain" and "Use again" on a runner server.
 */
class DrainServerController extends Controller
{
    public function __construct(private readonly SandboxServers $servers, private readonly ServerDrain $drain) {}

    public function store(string $server): RedirectResponse
    {
        $this->drain->start($this->servers->runner($server) ?? abort(404));

        return back();
    }

    public function destroy(string $server): RedirectResponse
    {
        $this->drain->stop($this->servers->runner($server) ?? abort(404));

        return back();
    }
}
