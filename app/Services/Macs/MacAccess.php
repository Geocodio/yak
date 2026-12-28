<?php

namespace App\Services\Macs;

use App\Enums\TaskMode;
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
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnRequester;

/**
 * Which threads may use a Mac. A Mac runs what the thread asks for, so every doubt refuses. Every query leaves the
 * visibility scopes out: the answer is the same whoever is signed in.
 */
class MacAccess
{
    private const string OFF = 'Mac builds are off for this repository. A Yak admin can turn them on.';

    private const string NOT_STARTED_BY_A_PERSON = 'Only a thread that a person started can use a Mac.';

    private const string NOBODY = 'Yak cannot tell which person this turn works for, so it cannot use a Mac.';

    public function __construct(private readonly RepositoryPeople $people) {}

    /** Why the thread may not use a Mac now, or null when it may. */
    public function refusal(Thread $thread): ?string
    {
        $repository = $this->repositoryOf($thread);

        if ($repository === null || ! $repository->mac_builds_enabled) {
            return self::OFF;
        }

        if (! $this->isStartedByPeople($thread)) {
            return self::NOT_STARTED_BY_A_PERSON;
        }

        $turn = $this->activeTurn($thread);
        $person = $this->personFor($thread);

        if ($turn === null || $person === null) {
            return self::NOBODY;
        }

        // Whoever wrote into the turn directs what runs, so each of them needs what the person needs.
        foreach ([$person, ...$this->authorsSteeredInto($turn)] as $author) {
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
     * Who steered the turn, apart from the reports of Yak and of sub-threads. Null stands for a writer without a Yak
     * account.
     *
     * @return list<User|null>
     */
    private function authorsSteeredInto(TaskRun $turn): array
    {
        return array_values(ThreadTurnMessage::query()
            ->where('task_run_id', $turn->id)
            ->where('kind', TurnMessageKind::Steer)
            ->get(['author_user_id', 'source'])
            ->reject(fn (ThreadTurnMessage $message): bool => $message->author_user_id === null
                && in_array($message->source, [...PendingSteeringMessage::YAK_SOURCES, PendingSteeringMessage::STACK_SOURCE], true))
            ->unique('author_user_id')
            ->map(fn (ThreadTurnMessage $message): ?User => User::query()->find($message->author_user_id))
            ->all());
    }

    /**
     * The thread, its root, the thread that started that root with `create_thread`, and so on to the first one.
     */
    private function isStartedByPeople(Thread $thread): bool
    {
        $seen = [];

        while (true) {
            $root = $thread->root_thread_id === null ? $thread : $this->find($thread->root_thread_id);

            if ($root === null || isset($seen[$root->id]) || ! $this->isStartedByPerson($thread) || ! $this->isStartedByPerson($root)) {
                return false;
            }

            $seen[$root->id] = true;
            $startedFromId = $this->firstTask($root)?->startedFromThreadId();

            if ($startedFromId === null) {
                return true;
            }

            $thread = $this->find($startedFromId);

            if ($thread === null) {
                return false;
            }
        }
    }

    private function isStartedByPerson(Thread $thread): bool
    {
        $task = $this->firstTask($thread);

        return $thread->created_by_user_id !== null
            && ! in_array($thread->source, [ThreadSource::Sentry, ThreadSource::Automation, ThreadSource::RepositoryResearch, ThreadSource::PreviewRepair], true)
            && ! $thread->isOfAutomation()
            && $task !== null
            && ! in_array($task->mode, [TaskMode::Review, TaskMode::Setup], true)
            && $this->repositoryOf($thread)?->mac_builds_enabled === true;
    }

    private function find(int $threadId): ?Thread
    {
        return Thread::query()->withoutGlobalScopes()->find($threadId);
    }

    private function firstTask(Thread $thread): ?YakTask
    {
        return YakTask::query()->withoutGlobalScopes()->where('thread_id', $thread->id)->oldest('id')->first();
    }

    private function repositoryOf(Thread $thread): ?Repository
    {
        return Repository::query()->withoutVisibilityScope()->where('slug', $thread->repo)->first();
    }
}
