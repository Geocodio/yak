<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\ReviewCopy;
use App\Models\Thread;
use App\Models\User;
use App\Services\Reviews\App\ReviewCopyShells;
use App\Services\Ssh\SshAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class SshTerminalCheckController extends Controller
{
    public function __invoke(Request $request, SshAccess $access, ReviewCopyShells $shells): JsonResponse|Response
    {
        $request->validate([
            'thread_id' => ['required', 'integer'],
            'user_id' => ['required', 'integer'],
        ]);

        $id = $request->integer('thread_id');
        $user = User::query()->find($request->integer('user_id'));

        // The host sends back the number it got for the shell, and that is negative for a running copy.
        if ($id < 0) {
            $mayStay = $shells->mayStay($user, ReviewCopy::findAnyones(-$id));
        } else {
            $thread = Thread::withoutGlobalScopes()->find($id);
            $mayStay = $thread !== null && $user !== null && $access->canOpenShell($user, $thread);
        }

        if (! $mayStay) {
            return response('', 403);
        }

        return response()->json((object) []);
    }
}
