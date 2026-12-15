<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Services\Remote\RemoteAudience;
use App\Services\Threads\Repos\RepositoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Whether Yak can reach a repository, for the start dialog's picker.
 */
class RepositoryAccessController extends Controller
{
    public function __invoke(Request $request, RepositoryAccess $access): JsonResponse
    {
        ['result' => $result, 'state' => $state] = $access->lookup(
            $request->validate(['repo' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9._-]+\/[A-Za-z0-9._-]+$/']])['repo'],
            RemoteAudience::forUser($request->user() ?? abort(403), ['repositoryAccess']),
        );

        // `allowed` and `reason` are the original answer; `state` tells a form that `loading` is not a refusal yet.
        return response()->json(['allowed' => $result->allowed, 'reason' => $result->reason, 'state' => $state]);
    }
}
