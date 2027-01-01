<?php

namespace App\Http\Controllers\Internal;

use App\Exceptions\ShellNotReady;
use App\Http\Controllers\Controller;
use App\Jobs\PlaceShellGitHubTokenJob;
use App\Models\ReviewCopy;
use App\Models\Thread;
use App\Models\User;
use App\Services\Reviews\App\ReviewCopyShells;
use App\Services\Ssh\InvalidSshKey;
use App\Services\Ssh\SandboxAuthorizedKeys;
use App\Services\Ssh\SandboxShellUser;
use App\Services\Ssh\SandboxSshAddress;
use App\Services\Ssh\SshAccess;
use App\Services\Ssh\SshPublicKey;
use App\Services\Ssh\SshWake;
use App\Services\Ssh\TerminalGrant;
use App\Services\Ssh\TerminalTokens;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class SshTerminalRedeemController extends Controller
{
    public function __invoke(
        Request $request,
        TerminalTokens $tokens,
        SshAccess $access,
        SshWake $wake,
        SandboxAuthorizedKeys $authorizedKeys,
        ReviewCopyShells $shells,
    ): JsonResponse|Response {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:128'],
            'public_key' => ['required', 'string', 'max:2000'],
            'origin' => ['required', 'string', 'max:255'],
        ]);

        $grant = $tokens->redeem($data['token'], $data['origin']);
        $user = $grant === null ? null : User::query()->find($grant->userId);
        $copyId = $grant?->idOf(TerminalGrant::REVIEW_COPY);

        if ($user !== null && $copyId !== null) {
            return $this->openCopy($user, ReviewCopy::findAnyones($copyId), $data['public_key'], $shells);
        }

        $threadId = $grant?->idOf(TerminalGrant::THREAD);
        $thread = $threadId === null ? null : Thread::withoutGlobalScopes()->find($threadId);

        if ($thread === null || $user === null || ! $access->canOpenShell($user, $thread)) {
            return $this->denied();
        }

        try {
            $key = SshPublicKey::parse($data['public_key']);
        } catch (InvalidSshKey) {
            return $this->denied();
        }

        $result = $wake->handle($thread);

        if ($result->state !== 'ready') {
            return $this->denied();
        }

        $access->recordShellUsers($thread, [$user->id]);

        $ttl = (int) config('yak.ssh.terminal_key_ttl');
        try {
            $authorizedKeys->addEphemeral($thread, $key, $ttl, $user->id);
        } catch (ShellNotReady) {
            return $this->denied();
        }

        PlaceShellGitHubTokenJob::dispatch($thread->id, $user->id);

        return response()->json([
            'thread_id' => $thread->id,
            'user_id' => $user->id,
            'user' => SandboxShellUser::nameFor($user),
            'address' => SandboxSshAddress::for($thread),
            'container' => $result->container,
            'ttl' => $ttl,
        ]);
    }

    /** No {@see PlaceShellGitHubTokenJob} here: the code of the pull request runs in the same sandbox and could read the token. */
    private function openCopy(User $user, ?ReviewCopy $copy, string $publicKey, ReviewCopyShells $shells): JsonResponse|Response
    {
        if ($copy === null || ! $shells->mayStay($user, $copy)) {
            return $this->denied();
        }

        $ttl = (int) config('yak.ssh.terminal_key_ttl');

        try {
            $shells->addKey($copy, $user, SshPublicKey::parse($publicKey), $ttl);
        } catch (InvalidSshKey|ShellNotReady|LockTimeoutException) {
            return $this->denied();
        }

        $shells->markUsed($copy);

        return response()->json([
            // The host counts shells by this number and sends it back with every check. Below zero it is never a thread.
            'thread_id' => -$copy->id,
            'user_id' => $user->id,
            'user' => SandboxShellUser::nameFor($user->id),
            'address' => SandboxSshAddress::for($copy),
            'container' => $copy->container_name,
            'ttl' => $ttl,
        ]);
    }

    private function denied(): Response
    {
        return response('', 403);
    }
}
