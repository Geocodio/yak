<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Services\Reviews\App\ReviewCopyShells;
use App\Services\Ssh\SandboxSshAddress;
use App\Services\Ssh\SshWake;
use App\Services\Ssh\SshWakeResult;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SshWakeController extends Controller
{
    public function __invoke(Request $request, SshWake $wake, ReviewCopyShells $shells): JsonResponse
    {
        $address = $request->validate(['address' => ['required', 'string', 'max:45']])['address'];
        $copy = SandboxSshAddress::copyFor($address);

        if ($copy !== null) {
            return response()->json($shells->hostState($copy)->toArray());
        }

        $thread = SandboxSshAddress::threadFor($address);

        return response()->json(($thread === null ? new SshWakeResult('no_sandbox') : $wake->handle($thread))->toArray());
    }
}
