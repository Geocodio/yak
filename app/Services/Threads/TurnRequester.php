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
            return TurnSpeaker::person($user, $prompt->source);
        }

        if ($prompt->source === TurnSpeaker::SENTRY_SOURCE) {
            return TurnSpeaker::nobody();
        }

        return filled($prompt->source) || filled($prompt->author_name)
            ? TurnSpeaker::outside($prompt->author_name, filled($prompt->source) ? (string) $prompt->source : 'thread')
            : TurnSpeaker::nobody();
    }

    /**
     * The message that says what the run was asked: its Prompt row when its text is filled, else its first message
     * with filled text that Yak did not write. Null for a turn that reads Yak's own text between threads or the text
     * of an automation.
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

        return in_array($opening?->source, PendingSteeringMessage::NAMED_SOURCES, true) ? null : $opening;
    }

    /**
     * The line that says what Yak's own text started the turn (a report, a new try, a run of an automation), or null
     * for a turn that a person asked for. A task's first turn stores no prompt text, so a report that joins it later
     * does not make it a report turn.
     *
     * @param  Collection<int, ThreadTurnMessage>  $messages  the messages of one run, oldest first
     */
    public static function stackLineOf(Collection $messages): ?string
    {
        $opening = self::openingOf($messages);
        $prompt = $messages->first(fn (ThreadTurnMessage $message): bool => $message->kind === TurnMessageKind::Prompt);

        return in_array($opening?->source, PendingSteeringMessage::NAMED_SOURCES, true) && $prompt?->text === '' ? StackText::line((string) $opening->text) : null;
    }

    /**
     * @param  Collection<int, ThreadTurnMessage>  $messages
     */
    private static function openingOf(Collection $messages): ?ThreadTurnMessage
    {
        $prompt = $messages->first(fn (ThreadTurnMessage $message): bool => $message->kind === TurnMessageKind::Prompt);

        return filled($prompt?->text) ? $prompt : $messages->first(fn (ThreadTurnMessage $message): bool => filled($message->text) && ! in_array($message->source, PendingSteeringMessage::YAK_SOURCES, true));
    }

    /**
     * The message by which a person asked for the run: typed in Yak, or sent through a channel. Only what was stored up
     * to the run's Prompt row asked for it; a message that came later was written into a turn that ran already. Null
     * for a run that Yak started by itself and for a run that holds the text of an automation, also when it carries the
     * name of a person.
     */
    public static function personsRequest(TaskRun $run): ?ThreadTurnMessage
    {
        $messages = ThreadTurnMessage::query()->where('task_run_id', $run->id)->orderBy('id')->get();
        $prompt = $messages->first(fn (ThreadTurnMessage $message): bool => $message->kind === TurnMessageKind::Prompt);

        if ($prompt === null || $messages->contains('source', PendingSteeringMessage::AUTOMATION_SOURCE)) {
            return null;
        }

        // The first turn of a sub-thread carries the person it works for and no text, because Yak wrote its brief.
        return $messages->first(fn (ThreadTurnMessage $message): bool => $message->id <= $prompt->id
            && (in_array($message->source, TurnSpeaker::OUTSIDE_SOURCES, true) || ($message->source === 'thread' && (filled($message->text) || $message->note_set !== null))));
    }

    /**
     * Whether the run is work of an automation: a run of it, or a turn that Yak started in its thread. A turn that a
     * person asked for in the same thread is not.
     */
    public static function isAutomationTurn(TaskRun $run): bool
    {
        return $run->source === PendingSteeringMessage::AUTOMATION_SOURCE && self::personsRequest($run) === null;
    }

    /**
     * Whether the limits of an automation hold in the run: it is of an automation, or reads the message of one, and no
     * person with a Yak account asked for it. Whoever Yak does not know never lifts them.
     */
    public static function keepsAutomationLimits(TaskRun $run): bool
    {
        $isOfAutomation = $run->source === PendingSteeringMessage::AUTOMATION_SOURCE
            || $run->thread?->isOfAutomation() === true
            || ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('source', PendingSteeringMessage::AUTOMATION_SOURCE)->exists();

        return $isOfAutomation && self::personsRequest($run)?->author_user_id === null;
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
