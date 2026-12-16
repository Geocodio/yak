<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\Thread;
use App\Models\User;
use App\Services\Ssh\ShellLocks;
use App\Services\Ssh\SshAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class SshTerminalCheckController extends Controller
{
    public function __invoke(Request $request, SshAccess $access, ShellLocks $locks): JsonResponse|Response
    {
        $request->validate([
            'thread_id' => ['required', 'integer'],
            'user_id' => ['required', 'integer'],
        ]);

        $thread = Thread::withoutGlobalScopes()->find($request->integer('thread_id'));
        $user = User::query()->find($request->integer('user_id'));

        if ($thread === null || $user === null) {
            return response('', 403);
        }

        $denial = $access->denial($user, $thread);

        // During a person's turn only a shell that its lock is warning or has frozen may live; any other is closed.
        if ($denial === 'person_turn' ? ! $locks->holdsShellOf($thread, $user) : $denial !== null) {
            return response('', 403);
        }

        return response()->json((object) []);
    }
}
