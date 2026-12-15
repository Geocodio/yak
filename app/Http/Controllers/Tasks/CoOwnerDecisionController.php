<?php

namespace App\Http\Controllers\Tasks;

use App\Http\Controllers\Controller;
use App\Http\Resources\CoOwnerPanelData;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\GitHubWriteAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Asks Yak to read a person's write access again for the latest co-owner request of a task's conversation. The
 * decisions themselves run in jobs queued by the thread and app routes.
 */
class CoOwnerDecisionController extends Controller
{
    public function checkAccess(Request $request, YakTask $task, GitHubWriteAccess $writeAccess): RedirectResponse
    {
        $coOwnerRequest = CoOwnerPanelData::latestRequest($task);
        abort_if($coOwnerRequest === null, 404);

        $writeAccess->forget($coOwnerRequest->repository, $this->user($request));

        return back();
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_if($user === null, 403);

        return $user;
    }
}
