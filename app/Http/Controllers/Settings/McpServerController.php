<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Jobs\Settings\RunSkillActionJob;
use App\Models\ActionRun;
use App\Services\Remote\ActionRuns;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class McpServerController extends Controller
{
    public function index(): RedirectResponse
    {
        return redirect()->route('connections.index');
    }

    /**
     * Removing a server runs the `claude` command line tool, so a queued job does it.
     */
    public function destroy(Request $request, string $name): RedirectResponse
    {
        $user = $request->user() ?? abort(401);
        ActionRuns::startAndDispatch($user, RunSkillActionJob::runKind('mcp-remove', $name), $user, fn (ActionRun $run) => RunSkillActionJob::dispatch('mcp-remove', ['name' => $name], $run->id));

        return back();
    }
}
