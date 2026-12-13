<?php

namespace App\Services\Threads;

use App\Enums\TaskRunKind;
use App\Enums\TurnMessageKind;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadAgent;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;

/**
 * In whose name Yak works: whose connection accounts a turn may use, and with whose rights it looks at other threads.
 * Everything that starts a turn for a sub-thread, and every tool that needs a person, asks here.
 */
class ActiveRequester
{
    /**
     * The person whose request the running turn serves. What a sub-thread still does after its turn counts to that turn.
     */
    public function for(Thread $thread): ?User
    {
        $turn = ThreadTurns::activeTurn($thread);

        return $turn === null && ! $thread->isChild() ? null : $this->ofLastTurn($thread, $turn);
    }

    /**
     * The person whose request the last turn of the thread served, also when that turn has ended.
     */
    public function ofLastTurn(Thread $thread, ?TaskRun $turn = null): ?User
    {
        $turn ??= TaskRun::query()->where('thread_id', $thread->id)->latest('id')->first();

        if ($thread->isChild()) {
            return self::ofSubThread($thread, $turn);
        }

        return $turn === null ? null : self::writerOf($turn, null);
    }

    /**
     * The person who wrote the text that a turn of a sub-thread works from. Yak's own text (a new try, red checks) goes
     * on with the brief, and so does a turn that is about to start (no `$turn`): they work for the author of the brief.
     * Text of a person without a Yak account, or of a thread that worked for nobody, has no person. Who started the
     * family, pressed a button or drove an earlier turn never counts.
     */
    public static function ofSubThread(Thread $child, ?TaskRun $turn = null): ?User
    {
        // The first task keeps the person who wrote the brief that the sub-thread started with.
        $authorId = Thread::query()->withoutGlobalScopes()->whereKey($child->id)->value('brief_by_user_id')
            ?? YakTask::query()->withoutGlobalScopes()->where('thread_id', $child->id)->oldest('id')->value('started_by_user_id');
        $author = $authorId === null ? null : User::query()->whereKey($authorId)->first();

        return $turn === null ? $author : self::writerOf($turn, $author);
    }

    /**
     * Who wrote the text of the turn; Yak's own text is work for `$workFor`. A reply to background agents has no text
     * and goes on with the turns that started them: for their one person, or for nobody when they had different ones.
     */
    private static function writerOf(TaskRun $turn, ?User $workFor): ?User
    {
        $speaker = TurnRequester::of($turn);

        if ($speaker->user !== null || ! in_array($speaker->source, [null, ...PendingSteeringMessage::YAK_SOURCES], true)) {
            return $speaker->user;
        }

        $originIds = $turn->kind === TaskRunKind::AgentFollowUp
            ? ThreadAgent::query()->where('follow_up_run_id', $turn->id)->distinct()->pluck('task_run_id')
            : collect();
        $writers = $originIds->isEmpty() ? collect([$workFor]) : $originIds
            ->map(fn (?int $id): ?User => ($origin = TaskRun::query()->whereKey($id)->first()) === null ? null : self::writerOf($origin, $workFor))
            ->unique(fn (?User $writer): ?int => $writer?->id);
        $person = $writers->count() === 1 ? $writers->first() : null;

        return $person === null || self::othersWroteInto($turn, $person->id) ? null : $person;
    }

    /**
     * Anybody may write into a turn that Yak started by itself. Their words never run with the accounts of the author of the brief.
     */
    private static function othersWroteInto(TaskRun $turn, int $authorId): bool
    {
        return ThreadTurnMessage::query()
            ->where('task_run_id', $turn->id)
            ->where('kind', TurnMessageKind::Steer)
            ->where(fn ($query) => $query->whereNull('source')->orWhereNotIn('source', PendingSteeringMessage::YAK_SOURCES))
            ->where(fn ($query) => $query->whereNull('author_user_id')->orWhere('author_user_id', '!=', $authorId))
            ->exists();
    }
}
