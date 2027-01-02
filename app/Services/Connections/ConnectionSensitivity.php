<?php

namespace App\Services\Connections;

use App\Enums\ConnectionAccess as Access;
use App\Enums\ThreadVisibility;
use App\Exceptions\ThreadActionRefused;
use App\Models\Connection;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadConnectionRequest;
use App\Models\ThreadConnectionUse;
use App\Models\ThreadParticipant;
use App\Models\ThreadShare;
use App\Models\User;
use App\Services\Projects\ProjectMoves;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadPageRevision;
use App\Services\Threads\ThreadSharing;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The rules for a sensitive connection. The first call in a thread family makes it private. When people who may not
 * use the connection can still see the thread, nothing is called until a person decides on a card. Afterwards the
 * thread can be shared only with people who may use the connection, also after the connection is turned off or removed.
 */
class ConnectionSensitivity
{
    public function __construct(private readonly ConnectionAccess $access, private readonly ThreadAccess $threadAccess) {}

    /**
     * Null when the call may go on, else the sentence for the agent.
     *
     * @param  int|null  $taskRunId  the turn that makes the call; none for an automation, which asks before its turn
     */
    public function guard(Thread $thread, Connection $connection, ?User $person, ?int $taskRunId = null): ?string
    {
        if (! $connection->is_sensitive) {
            return null;
        }

        return DB::transaction(function () use ($thread, $connection, $person, $taskRunId): ?string {
            $root = Thread::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($thread->root_thread_id ?? $thread->id);

            $requests = ThreadConnectionRequest::query()
                ->whereIn('thread_id', $this->familyIds($root))
                ->where('connection_id', $connection->id)
                ->where('kind', 'sensitive');

            if ($this->blocked($root, $connection)->isEmpty()) {
                if (! $this->makePrivate($root, $connection, $person)) {
                    return 'This thread has no owner, so Yak cannot make it private. Do not read ' . $connection->name . ' here.';
                }

                // Nobody has to decide any more, for example because an admin gave the owner access.
                if ($requests->where('state', 'open')->update(['state' => 'allowed']) > 0) {
                    ThreadPageRevision::bump($root->id);
                }

                return null;
            }

            $request = $requests->latest('id')->first();

            if ($request?->state === 'declined') {
                return 'A person chose that ' . $connection->name . ' is not read in this thread. Do not read it here.';
            }

            // The turn on the card says whose work goes on in this thread, so a turn of another thread never counts.
            $isOwnTurn = $taskRunId !== null && TaskRun::query()->whereKey($taskRunId)->where('thread_id', $root->id)->exists();

            if ($request?->state !== 'open') {
                ThreadConnectionRequest::query()->create(['thread_id' => $root->id, 'connection_id' => $connection->id, 'user_id' => $person?->id, 'kind' => 'sensitive', 'state' => 'open', 'task_run_id' => $isOwnTurn ? $taskRunId : null]);
                ThreadPageRevision::bump($root->id);
            } elseif ($isOwnTurn || $taskRunId === null) {
                $request->forceFill(['task_run_id' => $taskRunId])->save();
            }

            return $connection->name . ' holds sensitive data and other people can see this thread. Yak asked on the thread whether to make it private. Wait for the answer, then try again.';
        });
    }

    /**
     * A person answers the card. Allowing makes the thread private to the people who may use the connection. False
     * when the card was answered already.
     */
    public function decide(ThreadConnectionRequest $request, User $decider, bool $isAllowed): bool
    {
        $isAnswered = DB::transaction(function () use ($request, $decider, $isAllowed): bool {
            $root = Thread::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($request->thread->root_thread_id ?? $request->thread_id);
            $connection = Connection::withTrashed()->findOrFail($request->connection_id);
            $fresh = ThreadConnectionRequest::query()->lockForUpdate()->findOrFail($request->id);

            // Whoever decides second sees the first answer and changes nothing.
            if ($fresh->state !== 'open') {
                return false;
            }

            if (! $this->mayAnswer($decider, $root, $connection, $isAllowed)) {
                throw new AuthorizationException('You may not answer this card.');
            }

            if ($isAllowed) {
                foreach ($this->blocked($root, $connection) as $person) {
                    ThreadShare::query()->where('thread_id', $root->id)->where('user_id', $person->id)->get()->each->delete();
                }

                $this->makePrivate($root, $connection, $decider);
            }

            $fresh->forceFill(['state' => $isAllowed ? 'allowed' : 'declined', 'decided_by_user_id' => $decider->id])->save();

            return true;
        });

        ThreadPageRevision::bumpFamily($request->thread->root_thread_id ?? $request->thread_id);

        return $isAnswered;
    }

    /**
     * Whether the answer of this person counts. Allowing changes who can read the thread, so it needs a person who may
     * share it and may use the connection. Everybody who takes part may say no.
     */
    public function mayAnswer(User $person, Thread $thread, Connection $connection, bool $isAllowed): bool
    {
        return $isAllowed
            ? $this->access->isFor($person, $connection) && $this->threadAccess->canShare($person, $thread)
            : $this->threadAccess->canDrive($person, $thread);
    }

    /**
     * Who must do what before the thread can be made private, for a person who cannot allow it.
     */
    public function whoCanAllow(User $viewer, Thread $thread, Connection $connection): string
    {
        $owner = User::query()->find($thread->effectiveOwnerUserId());

        if ($owner !== null && $this->access->isFor($owner, $connection)) {
            return "Waiting for {$owner->name}, the owner of this thread.";
        }

        if ($connection->trashed()) {
            return $connection->name . ' was removed, so nobody can allow this.';
        }

        if ($owner !== null) {
            return $owner->is($viewer)
                ? "You own this thread, but you may not use {$connection->name}. An admin can add you in Settings, Connections."
                : "{$owner->name} owns this thread, but may not use {$connection->name}. An admin can add {$owner->name} in Settings, Connections.";
        }

        $names = $connection->users()->orderBy('name')->limit(3)->pluck('name');

        return $names->isEmpty()
            ? "Nobody may use {$connection->name}. An admin can add people in Settings, Connections."
            : "Waiting for a person who may use {$connection->name}, such as " . Arr::join($names->all(), ', ', ' or ') . '.';
    }

    /**
     * Refuses a share with a person who may not use a sensitive connection the thread family has read. Null people means everybody.
     *
     * @param  list<int>|null  $userIds
     *
     * @throws ThreadActionRefused
     */
    public function assertMayShare(Thread $root, ?array $userIds): void
    {
        foreach ($this->sensitiveUsesOf($root) as $connection) {
            $people = $userIds === null ? User::query()->get() : User::query()->whereKey($userIds)->get();

            if ($people->contains(fn (User $person): bool => ! $this->access->isFor($person, $connection))) {
                throw new ThreadActionRefused(ThreadActionRefused::SENSITIVE_CONNECTION, 'This thread read ' . $connection->name . ', so it can be shared only with people who may use it.', ['connection' => $connection->name], 422);
            }
        }
    }

    /**
     * Whether a person may open a file of the thread through a team link: they may use every sensitive connection
     * the family read, whenever the file was shared.
     */
    public function mayOpenFilesOf(Thread $thread, ?User $person): bool
    {
        return $this->sensitiveUsesOf($thread)->every(fn (Connection $connection): bool => $person !== null && $this->access->isFor($person, $connection));
    }

    /**
     * Whether text of the $source family may go into the current thread: everybody who can see the current thread may
     * use every sensitive connection the source family read.
     */
    public function mayCarryInto(Thread $currentRoot, Thread $source): bool
    {
        foreach ($this->sensitiveUsesOf($source) as $connection) {
            if (! $this->mayAllUse($currentRoot, $connection)) {
                return false;
            }
        }

        return true;
    }

    /** Whether everybody who can see the thread may use the connection. */
    public function mayAllUse(Thread $root, Connection $connection): bool
    {
        return $this->blocked($root, $connection)->isEmpty();
    }

    /**
     * Gives the current thread family the rules of the sensitive connections the source family read, before any text
     * moves. False when the current thread cannot be made private.
     *
     * @param  int|null  $taskRunId  the turn that moves the text, in either thread
     */
    public function carryInto(Thread $current, Thread $source, ?User $person, ?int $taskRunId): bool
    {
        return DB::transaction(function () use ($current, $source, $person, $taskRunId): bool {
            foreach ($this->sensitiveUsesOf($source) as $connection) {
                if ($this->guard($current, $connection, $person, $taskRunId) !== null) {
                    return false;
                }
            }

            return true;
        });
    }

    /**
     * Gives a new private thread the rules of sensitive connections whose data its first message holds.
     *
     * @param  Collection<int, Connection>  $connections
     */
    public function recordUses(Thread $thread, Collection $connections, User $person): void
    {
        $connections->each(fn (Connection $connection) => ThreadConnectionUse::query()->firstOrCreate(['root_thread_id' => $thread->root_thread_id ?? $thread->id, 'connection_id' => $connection->id], ['first_used_by_user_id' => $person->id]));
    }

    /**
     * The thread got files that can hold data of these connections, so it keeps their rules from now on. Data that is new to
     * a thread needs the confirmation of its owner again before a private thread publishes.
     *
     * @param  Collection<int, int>  $connectionIds
     */
    public function recordReceived(Thread $root, Collection $connectionIds): void
    {
        if ($connectionIds->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($root, $connectionIds): void {
            $new = Connection::withTrashed()->whereKey($connectionIds)->get()
                ->filter(fn (Connection $connection): bool => ThreadConnectionUse::query()->firstOrCreate(['root_thread_id' => $root->id, 'connection_id' => $connection->id])->wasRecentlyCreated);

            if ($new->contains(fn (Connection $connection): bool => $connection->is_sensitive)) {
                Thread::query()->withoutGlobalScopes()->whereKey($this->familyIds($root))->update(['publish_acknowledged_at' => null]);
            }
        });
    }

    /**
     * The sensitive connections that the family of the thread read.
     *
     * @return Collection<int, Connection>
     */
    public function sensitiveUsesOf(Thread $source): Collection
    {
        return Connection::withTrashed()->where('is_sensitive', true)
            ->whereIn('id', ThreadConnectionUse::query()->where('root_thread_id', $source->root_thread_id ?? $source->id)->select('connection_id'))->get();
    }

    /**
     * A thread that continues or replaces another keeps the sensitive connections the first one read.
     */
    public function copyUses(Thread $from, Thread $to): void
    {
        ThreadConnectionUse::query()->where('root_thread_id', $from->root_thread_id ?? $from->id)->get()
            ->each(fn (ThreadConnectionUse $use) => ThreadConnectionUse::query()->firstOrCreate(
                ['root_thread_id' => $to->id, 'connection_id' => $use->connection_id],
                ['first_used_by_user_id' => $use->first_used_by_user_id],
            ));
    }

    /**
     * @return Collection<int, User>
     */
    private function blocked(Thread $root, Connection $connection): Collection
    {
        return $this->threadAccess->peopleWhoCanSee($root)->get()->reject(fn (User $person): bool => $this->access->isFor($person, $connection))->values();
    }

    /**
     * Who still sees a team thread after it became private: everybody the connection was chosen for, or, when it is for
     * everyone, the people who took part.
     *
     * @return Collection<int, User>
     */
    private function peopleWhoKeep(Thread $root, Connection $connection, ?User $person): Collection
    {
        $tookPart = ThreadParticipant::query()->whereIn('thread_id', $this->familyIds($root))->pluck('user_id')->push($person?->id)->filter()->all();

        return $this->threadAccess->peopleWhoCanSee($root)
            ->when($connection->access === Access::Everyone, fn ($people) => $people->whereKey($tookPart))
            ->get()->filter(fn (User $member): bool => $this->access->isFor($member, $connection))->values();
    }

    /**
     * Records the use and makes the thread private. False, with nothing recorded, when the thread would stay visible
     * because nobody can own it.
     */
    private function makePrivate(Thread $root, Connection $connection, ?User $person): bool
    {
        $ownerId = $root->owner_user_id ?? $person->id ?? $root->created_by_user_id;

        if ($root->visibility !== ThreadVisibility::Private && $ownerId === null) {
            return false;
        }

        $use = ThreadConnectionUse::query()->firstOrCreate(['root_thread_id' => $root->id, 'connection_id' => $connection->id], ['first_used_by_user_id' => $person?->id]);

        if ($root->visibility === ThreadVisibility::Private) {
            // A thread made private by choice publishes freely; sensitive data entering it needs the owner's confirmation again.
            if ($use->wasRecentlyCreated) {
                Thread::query()->withoutGlobalScopes()->whereKey($this->familyIds($root))->update(['publish_acknowledged_at' => null]);
            }

            return true;
        }

        $keep = $this->peopleWhoKeep($root, $connection, $person);
        $root->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $ownerId])->save();
        app(ProjectMoves::class)->leaveBecausePrivate($root);

        foreach ($keep->where('id', '!=', $ownerId) as $member) {
            ThreadShare::query()->firstOrCreate(['thread_id' => $root->id, 'user_id' => $member->id]);
        }

        app(ThreadSharing::class)->syncSandboxKeys($root);
        ThreadPageRevision::bumpFamily($root->id);

        return true;
    }

    /**
     * @return list<int>
     */
    private function familyIds(Thread $root): array
    {
        return array_values(Thread::query()->withoutGlobalScopes()->where('root_thread_id', $root->id)->pluck('id')->push($root->id)->map(fn ($id): int => (int) $id)->all());
    }
}
