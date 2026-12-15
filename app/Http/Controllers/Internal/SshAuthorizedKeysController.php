<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Jobs\RefreshGitHubKeysJob;
use App\Services\Ssh\SshAccess;
use App\Services\Ssh\SshKeyDirectory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SshAuthorizedKeysController extends Controller
{
    public function __invoke(Request $request, SshKeyDirectory $directory, SshAccess $access): JsonResponse
    {
        $fingerprint = $request->validate(['fingerprint' => ['required', 'string', 'max:200']])['fingerprint'];

        $owner = $directory->userForFingerprint($fingerprint);

        if ($owner !== null) {
            // Answers from the keys on file; the refresh runs in a job, bounded by the cache ttl.
            RefreshGitHubKeysJob::dispatch($owner->id);
        }

        return response()->json(['lines' => $access->authorizedKeyLines($fingerprint)]);
    }
}
