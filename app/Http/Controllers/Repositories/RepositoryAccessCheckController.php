<?php

namespace App\Http\Controllers\Repositories;

use App\Http\Controllers\Controller;
use App\Jobs\Repositories\CheckRepositoryAccessJob;
use App\Models\ActionRun;
use App\Services\Remote\ActionRuns;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * "Check again" on the card of a person who sees no repositories.
 */
class RepositoryAccessCheckController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $user = $request->user() ?? abort(401);
        ActionRuns::startAndDispatch($user, CheckRepositoryAccessJob::RUN_KIND, $user, fn (ActionRun $run) => CheckRepositoryAccessJob::dispatch($run->id));

        return back();
    }
}
