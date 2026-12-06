<?php

namespace App\Services\Threads;

use App\DataTransferObjects\TurnSpeaker;
use App\Enums\TurnMessageKind;
use App\Models\TaskRun;
use App\Models\ThreadTurnMessage;
use App\Models\User;

/**
 * Who a turn works for: the author of its first prompt. The requester steers the turn; anyone else's message waits
 * as its own request. A turn that carries no author (Yak's own work) has nobody, and anyone may steer it.
 */
class TurnRequester
{
    public static function of(TaskRun $run): TurnSpeaker
    {
        $prompt = ThreadTurnMessage::query()
            ->where('task_run_id', $run->id)
            ->where('kind', TurnMessageKind::Prompt)
            ->orderBy('id')
            ->first(['author_user_id', 'author_name', 'source']);

        if ($prompt === null) {
            return TurnSpeaker::nobody();
        }

        $user = $prompt->author_user_id === null ? null : User::query()->find($prompt->author_user_id);

        if ($user !== null) {
            return TurnSpeaker::person($user);
        }

        return filled($prompt->source) || filled($prompt->author_name)
            ? TurnSpeaker::outside($prompt->author_name, filled($prompt->source) ? (string) $prompt->source : 'thread')
            : TurnSpeaker::nobody();
    }

    public static function userIdOf(TaskRun $run): ?int
    {
        return ThreadTurnMessage::query()
            ->where('task_run_id', $run->id)
            ->where('kind', TurnMessageKind::Prompt)
            ->orderBy('id')
            ->value('author_user_id');
    }

    /**
     * Whether `$user` may steer the run: it works for nobody, or for them.
     */
    public static function mayRedirect(TaskRun $run, User $user): bool
    {
        $requester = self::of($run);

        return $requester->isNobody() || $requester->user?->id === $user->id;
    }
}
