<?php

namespace App\Services\Macs;

use App\Enums\TaskMode;
use App\Enums\TaskRunKind;
use App\Enums\ThreadSource;
use App\Enums\TurnMessageKind;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\ActiveRequester;
use App\Services\Threads\ThreadRequesters;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnRequester;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Which threads may use a Mac. A Mac runs what the thread asks for, so every doubt refuses. Every query leaves the
 * visibility scopes out: the answer is the same whoever is signed in.
 */
class MacAccess
{
    private const string OFF = 'Mac builds are off for this repository. A Yak admin can turn them on.';

    private const string NOT_STARTED_BY_A_PERSON = 'Only a thread that a person started can use a Mac.';

    private const string NOBODY = 'Yak cannot tell which person this turn works for, so it cannot use a Mac.';

    private const string WRITTEN_INTO = 'Another thread wrote into this one, so it cannot use a Mac. Start a new thread for it.';

    private const string UNKNOWN_HISTORY = 'Yak does not know the whole history of this thread, so it cannot use a Mac. Start a new thread for it.';

    public function __construct(private readonly RepositoryPeople $people, private readonly ThreadRequesters $requesters) {}

    /** Why the thread may not use a Mac now, or null when it may. */
    public function refusal(Thread $thread): ?string
    {
        $families = [$thread->id => $thread];
        $firstTasks = [];
        $refusal = $this->chainRefusal($thread, $families, $firstTasks);
        $repository = $this->repositoryOf($thread);

        if ($refusal !== null || $repository === null) {
            return $refusal ?? self::OFF;
        }

        // Threads that continue each other are one family, so each family is read once.
        $threadIds = [];
        $readFrom = [];

        foreach ($families as $member) {
            if (! isset($threadIds[$member->id])) {
                $readFrom[] = $member;
                $threadIds += array_flip($this->requesters->familyIds($member));
            }
        }

        $threadIds = array_keys($threadIds);

        // Without a whole record, nobody can say who shaped the thread: one from before shells were recorded, or one that lost a connected thread.
        if (DB::table('threads')->whereIn('id', $threadIds)->where('has_known_history', false)->exists()) {
            return self::UNKNOWN_HISTORY;
        }

        if ($this->holdsTextOfAnotherThread($threadIds)) {
            return self::WRITTEN_INTO;
        }

        $person = $this->personFor($thread);

        if ($person === null) {
            return self::NOBODY;
        }

        // Whoever shaped the work, at any time, directs what runs, so each of them needs what the person needs.
        $authors = [$person];

        foreach ($readFrom as $member) {
            array_push($authors, ...$this->requesters->everyoneWhoAskedIn($member)->pluck('user')->all());
        }

        // A shell can change the files too. A deleted person's row has no user and reads as nobody.
        $shellUserIds = DB::table('thread_shell_users')->whereIn('thread_id', $threadIds)->distinct()->pluck('user_id');
        $shellUsers = User::query()->findMany($shellUserIds->filter())->keyBy('id');
        array_push($authors, ...$shellUserIds->map(fn (?int $userId): ?User => $userId === null ? null : $shellUsers->get($userId))->all());

        foreach ($authors as $author) {
            if ($author === null) {
                return self::NOBODY;
            }

            if ($this->people->permission($author, $repository)?->canWrite() !== true) {
                return "{$author->name} needs write access to this repository on GitHub to use a Mac.";
            }
        }

        return null;
    }

    /** The person the running turn works for. */
    public function personFor(Thread $thread): ?User
    {
        $turn = $this->activeTurn($thread);

        if ($turn === null || TurnRequester::keepsAutomationLimits($turn)) {
            return null;
        }

        if ($thread->isChild()) {
            return ActiveRequester::ofSubThread($thread, $turn);
        }

        return ActiveRequester::writerOf($turn, User::query()->find($thread->created_by_user_id));
    }

    private function activeTurn(Thread $thread): ?TaskRun
    {
        // The thread is set on the run, so no scope can hide it from the rules that read it there.
        return TaskRun::query()->withoutGlobalScopes()
            ->where('thread_id', $thread->id)
            ->whereIn('turn_state', ThreadTurns::ACTIVE_STATES)
            ->latest('id')
            ->first()
            ?->setRelation('thread', $thread);
    }

    /**
     * The thread and its root, and the same for every thread they come from: the one they continue or follow, and the
     * one that started the root with `create_thread`. A loop among them refuses.
     *
     * @param  array<int, Thread>  $families  gets every root on the way, whose families hold all who asked
     * @param  array<int, ?YakTask>  $firstTasks  the first tasks looked up in this check
     * @param  array<int, true>  $path  the threads that led here
     * @param  array<int, true>  $passed  the threads checked before, which a second way in need not walk again
     */
    private function chainRefusal(Thread $thread, array &$families, array &$firstTasks, array $path = [], array &$passed = []): ?string
    {
        if (isset($passed[$thread->id])) {
            return null;
        }

        $root = $thread->root_thread_id === null ? $thread : $this->find($thread->root_thread_id);

        if (isset($path[$thread->id]) || $root === null) {
            return self::NOT_STARTED_BY_A_PERSON;
        }

        $path[$thread->id] = true;
        $families[$root->id] = $root;

        foreach ([$thread, $root] as $member) {
            if ($this->repositoryOf($member)?->mac_builds_enabled !== true) {
                return self::OFF;
            }

            if (! $this->isStartedByPerson($member, $firstTasks)) {
                return self::NOT_STARTED_BY_A_PERSON;
            }
        }

        $sourceIds = array_filter([
            $thread->continued_from_thread_id,
            $root->continued_from_thread_id,
            $thread->follows_thread_id,
            $root->follows_thread_id,
            $this->firstTask($root, $firstTasks)?->startedFromThreadId(),
        ]);

        foreach (array_unique($sourceIds) as $sourceId) {
            $source = $this->find($sourceId);
            $refusal = $source === null ? self::NOT_STARTED_BY_A_PERSON : $this->chainRefusal($source, $families, $firstTasks, $path, $passed);

            if ($refusal !== null) {
                return $refusal;
            }
        }

        $passed[$thread->id] = true;

        return null;
    }

    /**
     * Whether Claude wrote into one of these threads from a thread that the chain does not follow. The request that
     * opened a thread made with `create_thread` is the exception: the chain checks the thread it came from.
     *
     * @param  list<int>  $threadIds
     */
    private function holdsTextOfAnotherThread(array $threadIds): bool
    {
        $tasks = YakTask::query()->withoutGlobalScopes()->whereIn('thread_id', $threadIds)->oldest('id')->get(['id', 'thread_id', 'context', 'clarification_rounds']);

        // An answer can reach Claude without a message of its own, and a folded message is left only in its send key.
        if ($tasks->contains(fn (YakTask $task): bool => collect($task->clarificationRounds())->contains('answered_via', PendingSteeringMessage::AGENT_SOURCE))
            || DB::table('drained_send_keys')->whereIn('root_task_id', $tasks->pluck('id'))->where('source', PendingSteeringMessage::AGENT_SOURCE)->exists()) {
            return true;
        }

        $openingIds = $tasks->unique('thread_id')
            ->filter(fn (YakTask $task): bool => $task->startedFromThreadId() !== null)
            ->flatMap(fn (YakTask $task): array => $this->promptsOfTheOpeningRequest($task))
            ->all();

        return ThreadTurnMessage::query()
            ->whereIn('kind', [TurnMessageKind::Prompt, TurnMessageKind::Steer])
            ->where('source', PendingSteeringMessage::AGENT_SOURCE)
            ->whereKeyNot($openingIds)
            ->whereHas('taskRun', fn (Builder $run) => $run->withoutGlobalScopes()->whereIn('thread_id', $threadIds))
            ->exists();
    }

    /**
     * The prompts of the jobs that run the task's own request, also again. Such a job stores no text, while a message
     * stores what it says, or an empty text when it waited in the queue, also one that starts the first turn.
     *
     * @return list<int>
     */
    private function promptsOfTheOpeningRequest(YakTask $task): array
    {
        return array_values(ThreadTurnMessage::query()
            ->where('kind', TurnMessageKind::Prompt)
            ->whereNull('text')
            ->whereHas('taskRun', fn (Builder $run) => $run->withoutGlobalScopes()->where('yak_task_id', $task->id)->whereIn('kind', [TaskRunKind::Initial, TaskRunKind::Retry, TaskRunKind::Research]))
            ->pluck('id')
            ->all());
    }

    /** @param  array<int, ?YakTask>  $firstTasks */
    private function isStartedByPerson(Thread $thread, array &$firstTasks): bool
    {
        $task = $this->firstTask($thread, $firstTasks);

        return $thread->created_by_user_id !== null
            && ! in_array($thread->source, [ThreadSource::Sentry, ThreadSource::Automation, ThreadSource::RepositoryResearch, ThreadSource::PreviewRepair], true)
            && ! $thread->isOfAutomation()
            && $task !== null
            && ! in_array($task->mode, [TaskMode::Review, TaskMode::Setup], true);
    }

    private function find(int $threadId): ?Thread
    {
        return Thread::query()->withoutGlobalScopes()->find($threadId);
    }

    /**
     * The task that holds the thread's request: the oldest one, also of those that left for another thread. Null when the
     * thread it moved to is not known, because nothing else says where the request came from.
     *
     * @param  array<int, ?YakTask>  $firstTasks  by thread id, so that one check walks each link once
     */
    private function firstTask(Thread $thread, array &$firstTasks): ?YakTask
    {
        if (! array_key_exists($thread->id, $firstTasks)) {
            $firstTasks[$thread->id] = $this->findFirstTask($thread, $firstTasks);
        }

        return $firstTasks[$thread->id];
    }

    /** @param  array<int, ?YakTask>  $firstTasks */
    private function findFirstTask(Thread $thread, array &$firstTasks): ?YakTask
    {
        $own = YakTask::query()->withoutGlobalScopes()->where('thread_id', $thread->id)->oldest('id')->first();

        // A moved thread without the link could have held anything.
        if ($thread->moved_to_thread_id === null) {
            return $thread->close_reason === 'moved' ? null : $own;
        }

        // Ids only grow along moves, so this ends.
        $target = $thread->moved_to_thread_id > $thread->id ? $this->find($thread->moved_to_thread_id) : null;
        $moved = $target === null ? null : $this->firstTask($target, $firstTasks);

        if ($moved === null) {
            return null;
        }

        return $own !== null && $own->id < $moved->id ? $own : $moved;
    }

    private function repositoryOf(Thread $thread): ?Repository
    {
        return Repository::query()->withoutVisibilityScope()->where('slug', $thread->repo)->first();
    }
}
