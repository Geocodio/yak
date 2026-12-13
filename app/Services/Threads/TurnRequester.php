<?php

namespace App\Services\Threads;

use App\DataTransferObjects\TurnSpeaker;
use App\Enums\TurnMessageKind;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Stacks\StackText;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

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

    /**
     * The message that says what the run was asked: its Prompt row when its text is filled, else its first message
     * with filled text that Yak did not write. Null for a turn that reads Yak's own text between threads.
     */
    public static function requestMessage(TaskRun $run): ?ThreadTurnMessage
    {
        return self::requestMessageOf(ThreadTurnMessage::query()->where('task_run_id', $run->id)->orderBy('id')->get());
    }

    /**
     * {@see requestMessage()} for messages of one run that are already loaded, oldest first.
     *
     * @param  Collection<int, ThreadTurnMessage>  $messages
     */
    public static function requestMessageOf(Collection $messages): ?ThreadTurnMessage
    {
        $opening = self::openingOf($messages);

        return $opening?->source === PendingSteeringMessage::STACK_SOURCE ? null : $opening;
    }

    /**
     * The line that says what Yak's own text started the turn (a report, a new try, the test of all parts), or null
     * for a turn that a person asked for. A task's first turn stores no prompt text, so a report that joins it later
     * does not make it a report turn.
     *
     * @param  Collection<int, ThreadTurnMessage>  $messages  the messages of one run, oldest first
     */
    public static function stackLineOf(Collection $messages): ?string
    {
        $opening = self::openingOf($messages);
        $prompt = $messages->first(fn (ThreadTurnMessage $message): bool => $message->kind === TurnMessageKind::Prompt);

        return $opening?->source === PendingSteeringMessage::STACK_SOURCE && $prompt?->text === '' ? StackText::line((string) $opening->text) : null;
    }

    /**
     * @param  Collection<int, ThreadTurnMessage>  $messages
     */
    private static function openingOf(Collection $messages): ?ThreadTurnMessage
    {
        $prompt = $messages->first(fn (ThreadTurnMessage $message): bool => $message->kind === TurnMessageKind::Prompt);

        return filled($prompt?->text) ? $prompt : $messages->first(fn (ThreadTurnMessage $message): bool => filled($message->text) && ! in_array($message->source, PendingSteeringMessage::YAK_SOURCES, true));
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
     * Whether `$user` may steer the run.
     */
    public static function mayRedirect(TaskRun $run, User $user): bool
    {
        return self::mayRedirectAs($run, $user->id);
    }

    /**
     * Whether the person with `$userId` may steer the run: it works for nobody, or for them, or for a sender without
     * a Yak account while no other Yak person has worked in the thread, so the one Yak person keeps steering. Read
     * without the thread visibility scope, so the answer does not depend on who is signed in.
     */
    public static function mayRedirectAs(TaskRun $run, ?int $userId): bool
    {
        $requester = self::of($run);

        if ($requester->isNobody()) {
            return true;
        }

        if ($userId === null) {
            return false;
        }

        if ($requester->user !== null) {
            return $requester->user->id === $userId;
        }

        return DB::table('threads')->where('id', $run->thread_id)->whereNull('shared_work_started_at')->exists()
            && ! DB::table('thread_participants')->where('thread_id', $run->thread_id)->where('user_id', '!=', $userId)->exists();
    }
}
