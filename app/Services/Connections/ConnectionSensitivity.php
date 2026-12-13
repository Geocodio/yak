<?php

namespace App\Services\Connections;

use App\Enums\ThreadVisibility;
use App\Exceptions\ThreadActionRefused;
use App\Models\Connection;
use App\Models\Thread;
use App\Models\ThreadConnectionRequest;
use App\Models\ThreadConnectionUse;
use App\Models\ThreadShare;
use App\Models\User;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadPageRevision;
use App\Services\Threads\ThreadSharing;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The rules for a sensitive connection. The first call in a thread family makes it private. When people who may not
 * use the connection can still see the thread, nothing is called until a person decides on a card. Afterwards the
 * thread can be shared only with people who may use the connection.
 */
class ConnectionSensitivity
{
    public function __construct(private readonly ConnectionAccess $access, private readonly ThreadAccess $threadAccess) {}

    /**
     * Null when the call may go on, else the sentence for the agent.
     */
    public function guard(Thread $thread, Connection $connection, ?User $person): ?string
    {
        if (! $connection->is_sensitive) {
            return null;
        }

        return DB::transaction(function () use ($thread, $connection, $person): ?string {
            $root = Thread::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($thread->root_thread_id ?? $thread->id);

            if ($this->blocked($root, $connection)->isEmpty()) {
                return $this->makePrivate($root, $connection, $person)
                    ? null
                    : 'This thread has no owner, so Yak cannot make it private. Do not read ' . $connection->name . ' here.';
            }

            $request = ThreadConnectionRequest::query()
                ->whereIn('thread_id', $this->familyIds($root))
                ->where('connection_id', $connection->id)
                ->where('kind', 'sensitive')
                ->latest('id')
                ->first();

            if ($request?->state === 'declined') {
                return 'A person chose that ' . $connection->name . ' is not read in this thread. Do not read it here.';
            }

            if ($request?->state !== 'open') {
                ThreadConnectionRequest::query()->create(['thread_id' => $root->id, 'connection_id' => $connection->id, 'user_id' => $person?->id, 'kind' => 'sensitive', 'state' => 'open']);
                ThreadPageRevision::bump($root->id);
            }

            return $connection->name . ' holds sensitive data and other people can see this thread. Yak asked on the thread whether to make it private. Wait for the answer, then try again.';
        });
    }

    /**
     * A person answers the card. Allowing makes the thread private to the people who may use the connection.
     */
    public function decide(ThreadConnectionRequest $request, User $decider, bool $isAllowed): void
    {
        DB::transaction(function () use ($request, $decider, $isAllowed): void {
            $root = Thread::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($request->thread->root_thread_id ?? $request->thread_id);
            $connection = Connection::query()->findOrFail($request->connection_id);
            $fresh = ThreadConnectionRequest::query()->lockForUpdate()->findOrFail($request->id);

            // Whoever decides second sees the first answer and changes nothing.
            if ($fresh->state !== 'open') {
                return;
            }

            // Allowing changes who can read the thread, so it needs a person who may share it and may use the connection.
            $mayAnswer = $isAllowed
                ? $this->access->mayUse($decider, $connection) && $this->threadAccess->canShare($decider, $root)
                : $this->threadAccess->canDrive($decider, $root);

            if (! $mayAnswer) {
                throw new AuthorizationException('You may not answer this card.');
            }

            if ($isAllowed) {
                $keep = $this->threadAccess->peopleWhoCanSee($root)->get()->filter(fn (User $person): bool => $this->access->mayUse($person, $connection));

                foreach ($this->blocked($root, $connection) as $person) {
                    ThreadShare::query()->where('thread_id', $root->id)->where('user_id', $person->id)->get()->each->delete();
                }

                $this->makePrivate($root, $connection, $decider);

                foreach ($keep->where('id', '!=', $root->owner_user_id) as $person) {
                    ThreadShare::query()->firstOrCreate(['thread_id' => $root->id, 'user_id' => $person->id]);
                }
            }

            $fresh->forceFill(['state' => $isAllowed ? 'allowed' : 'declined', 'decided_by_user_id' => $decider->id])->save();
        });

        ThreadPageRevision::bump($request->thread_id);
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
        $connections = Connection::query()->where('is_sensitive', true)
            ->whereIn('id', ThreadConnectionUse::query()->where('root_thread_id', $root->id)->select('connection_id'))->get();

        foreach ($connections as $connection) {
            $people = $userIds === null ? User::query()->get() : User::query()->whereKey($userIds)->get();

            if ($people->contains(fn (User $person): bool => ! $this->access->mayUse($person, $connection))) {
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
        return $this->sensitiveUsesOf($thread)->every(fn (Connection $connection): bool => $person !== null && $this->access->mayUse($person, $connection));
    }

    /**
     * Whether text of the $source family may go into the current thread: everybody who can see the current thread may
     * use every sensitive connection the source family read.
     */
    public function mayCarryInto(Thread $currentRoot, Thread $source): bool
    {
        foreach ($this->sensitiveUsesOf($source) as $connection) {
            if ($this->blocked($currentRoot, $connection)->isNotEmpty()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Gives the current thread family the rules of the sensitive connections the source family read, before any text
     * moves. False when the current thread cannot be made private.
     */
    public function carryInto(Thread $current, Thread $source, ?User $person): bool
    {
        return DB::transaction(function () use ($current, $source, $person): bool {
            foreach ($this->sensitiveUsesOf($source) as $connection) {
                if ($this->guard($current, $connection, $person) !== null) {
                    return false;
                }
            }

            return true;
        });
    }

    /**
     * @return Collection<int, Connection>
     */
    private function sensitiveUsesOf(Thread $source): Collection
    {
        return Connection::query()->where('is_sensitive', true)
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
        return $this->threadAccess->peopleWhoCanSee($root)->get()->reject(fn (User $person): bool => $this->access->mayUse($person, $connection))->values();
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

        ThreadConnectionUse::query()->firstOrCreate(['root_thread_id' => $root->id, 'connection_id' => $connection->id], ['first_used_by_user_id' => $person?->id]);

        if ($root->visibility === ThreadVisibility::Private) {
            return true;
        }

        $root->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $ownerId])->save();
        app(ThreadSharing::class)->syncSandboxKeys($root);
        ThreadPageRevision::bump($root->id);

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
