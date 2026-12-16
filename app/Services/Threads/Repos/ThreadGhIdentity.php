<?php

namespace App\Services\Threads\Repos;

use App\DataTransferObjects\GhIdentity;
use App\Models\PendingSteeringMessage;
use App\Models\Thread;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnRequester;

/**
 * Decides whose GitHub identity `gh` carries in a thread: the person the running turn works for when they have a
 * linked GitHub token, Yak's own app for unattended work, read-only for anyone else. It never calls GitHub.
 */
class ThreadGhIdentity
{
    public static function for(Thread $thread): GhIdentity
    {
        $turn = ThreadTurns::activeTurn($thread);

        if ($turn === null) {
            return GhIdentity::bot();
        }

        $requester = TurnRequester::of($turn);

        if ($requester->isNobody()
            || $requester->source === PendingSteeringMessage::AUTOMATION_SOURCE
            || ($requester->user === null && in_array($requester->source, PendingSteeringMessage::YAK_SOURCES, true))) {
            return GhIdentity::bot();
        }

        $user = $requester->user;

        if ($user === null) {
            return GhIdentity::read();
        }

        return $user->hasLinkedGitHub() && $user->github_access_token !== null ? GhIdentity::person($user) : GhIdentity::read($user);
    }
}
