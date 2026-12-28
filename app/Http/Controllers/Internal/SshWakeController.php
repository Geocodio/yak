<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Services\Ssh\SandboxSshAddress;
use App\Services\Ssh\SshAccess;
use App\Services\Ssh\SshWake;
use App\Services\Ssh\SshWakeResult;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SshWakeController extends Controller
{
    public function __invoke(Request $request, SshWake $wake, SshAccess $access): JsonResponse
    {
        $address = $request->validate(['address' => ['required', 'string', 'max:45']])['address'];
        $thread = SandboxSshAddress::threadFor($address);

        $result = $thread === null ? new SshWakeResult('no_sandbox') : $wake->handle($thread);

        // Which key the connection will use is not known yet, so every person whose key the sandbox holds counts.
        if ($thread !== null && $result->state === 'ready') {
            $access->recordShellUsers($thread, $access->drivers($thread));
        }

        return response()->json($result->toArray());
    }
}
