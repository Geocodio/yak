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
use Illuminate\Support\Collection;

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
     * The person a Yak tool acts as. A turn that an automation started has nobody: the automation's creator wrote its
     * prompt, but no person asked for this turn, so steer and request tools refuse.
     */
    public function forTool(Thread $thread): ?User
    {
        $turn = ThreadTurns::activeTurn($thread);

        return $turn !== null && TurnRequester::keepsAutomationLimits($turn) ? null : $this->for($thread);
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
     * Whether the last request in a main thread was this person's. Turns that Yak started by itself after it, such as a CI
     * fix, go on with that request, unless somebody else wrote into them.
     */
    public function askedLast(User $person, Thread $thread): bool
    {
        foreach (TaskRun::query()->where('thread_id', $thread->id)->lazyByIdDesc(20) as $turn) {
            if (self::writerOf($turn, $person)?->id !== $person->id) {
                return false;
            }

            if (self::writerOf($turn, null)?->id === $person->id) {
                return true;
            }
        }

        return false;
    }

    /**
     * The person who wrote the text that a turn of a sub-thread works from. Yak's own text (a new try, red checks) goes
     * on with the brief, and so does a turn that is about to start (no `$turn`): they work for the author of the brief.
     * Text of a person without a Yak account, or of a thread that worked for nobody, has no person. Who started the
     * family, pressed a button or drove an earlier turn never counts.
     */
    public static function ofSubThread(Thread $child, ?TaskRun $turn = null): ?User
    {
        $authorId = self::briefAuthorId($child->fresh() ?? $child, YakTask::query()->withoutGlobalScopes()->where('thread_id', $child->id)->oldest('id')->limit(1)->get(['id', 'started_by_user_id']));
        $author = $authorId === null ? null : User::query()->whereKey($authorId)->first();

        return $turn === null ? $author : self::writerOf($turn, $author);
    }

    /**
     * Whom a thread asks, and who hears that it failed, when the question or the failure names nobody itself: the author
     * of the brief of a sub-thread, else the person who asked for the latest task, else the person who took on a thread
     * that Yak started, also for the sub-threads it had by then.
     *
     * @param  Collection<int, YakTask>  $tasks  the tasks of the thread, oldest first
     */
    public static function personIdFor(Thread $thread, Collection $tasks): ?int
    {
        return ($thread->isChild() ? self::briefAuthorId($thread, $tasks) : $tasks->last()?->started_by_user_id) ?? $thread->created_by_user_id ?? $thread->effectiveOwnerUserId();
    }

    /**
     * The first task keeps the person who wrote the brief that the sub-thread started with.
     *
     * @param  Collection<int, YakTask>  $tasks  oldest first
     */
    private static function briefAuthorId(Thread $child, Collection $tasks): ?int
    {
        return $child->brief_by_user_id ?? $tasks->first()?->started_by_user_id;
    }

    /**
     * Who wrote the text of the turn; Yak's own text is work for `$workFor`. A reply to background agents has no text
     * and goes on with the turns that started them: for their one person, or for nobody when they had different ones.
     */
    public static function writerOf(TaskRun $turn, ?User $workFor): ?User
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
