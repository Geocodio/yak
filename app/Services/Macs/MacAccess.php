<?php

namespace App\Services\Macs;

use App\Enums\TaskMode;
use App\Enums\ThreadSource;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\ActiveRequester;
use App\Services\Threads\ThreadRequesters;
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

    public function __construct(private readonly RepositoryPeople $people, private readonly ThreadRequesters $requesters) {}

    /** Why the thread may not use a Mac now, or null when it may. */
    public function refusal(Thread $thread): ?string
    {
        $families = [$thread->id => $thread];
        $refusal = $this->chainRefusal($thread, $families);
        $repository = $this->repositoryOf($thread);

        if ($refusal !== null || $repository === null) {
            return $refusal ?? self::OFF;
        }

        $person = $this->personFor($thread);

        if ($person === null) {
            return self::NOBODY;
        }

        // Whoever shaped the work, at any time, directs what runs, so each of them needs what the person needs.
        $authors = [$person];

        foreach ($families as $member) {
            array_push($authors, ...$this->requesters->everyoneWhoAskedIn($member)->pluck('user')->all());
        }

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
     * The thread and its root, and the same for every thread they come from: the one they continue, and the one that
     * started the root with `create_thread`. A loop among them refuses.
     *
     * @param  array<int, Thread>  $families  gets every root on the way, whose families hold all who asked
     * @param  array<int, true>  $path  the threads that led here
     * @param  array<int, true>  $passed  the threads checked before, which a second way in need not walk again
     */
    private function chainRefusal(Thread $thread, array &$families, array $path = [], array &$passed = []): ?string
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

            if (! $this->isStartedByPerson($member)) {
                return self::NOT_STARTED_BY_A_PERSON;
            }
        }

        $sourceIds = array_filter([$thread->continued_from_thread_id, $root->continued_from_thread_id, $this->firstTask($root)?->startedFromThreadId()]);

        foreach (array_unique($sourceIds) as $sourceId) {
            $source = $this->find($sourceId);
            $refusal = $source === null ? self::NOT_STARTED_BY_A_PERSON : $this->chainRefusal($source, $families, $path, $passed);

            if ($refusal !== null) {
                return $refusal;
            }
        }

        $passed[$thread->id] = true;

        return null;
    }

    private function isStartedByPerson(Thread $thread): bool
    {
        $task = $this->firstTask($thread);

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

    private function firstTask(Thread $thread): ?YakTask
    {
        return YakTask::query()->withoutGlobalScopes()->where('thread_id', $thread->id)->oldest('id')->first();
    }

    private function repositoryOf(Thread $thread): ?Repository
    {
        return Repository::query()->withoutVisibilityScope()->where('slug', $thread->repo)->first();
    }
}
