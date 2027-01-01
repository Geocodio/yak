<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Services\Reviews\App\ReviewCopyShells;
use App\Services\Ssh\SandboxSshAddress;
use App\Services\Ssh\SshAccess;
use App\Services\Ssh\SshWake;
use App\Services\Ssh\SshWakeResult;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SshWakeController extends Controller
{
    public function __invoke(Request $request, SshWake $wake, ReviewCopyShells $shells, SshAccess $access): JsonResponse
    {
        $address = $request->validate(['address' => ['required', 'string', 'max:45']])['address'];
        $copy = SandboxSshAddress::copyFor($address);

        if ($copy !== null) {
            return response()->json($shells->hostState($copy)->toArray());
        }

        $thread = SandboxSshAddress::threadFor($address);

        $result = $thread === null ? new SshWakeResult('no_sandbox') : $wake->handle($thread);

        // Which key the connection will use is not known yet, so every person whose key the sandbox holds counts.
        if ($thread !== null && $result->state === 'ready') {
            $access->recordShellUsers($thread, $result->shellUserIds);
        }

        return response()->json($result->toArray());
    }
}
