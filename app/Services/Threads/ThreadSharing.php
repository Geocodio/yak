<?php

namespace App\Services\Threads;

use App\Enums\CoOwnerRequestStatus;
use App\Enums\ThreadAccessRequestStatus;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadShareMode;
use App\Enums\ThreadVisibility;
use App\Jobs\SyncSandboxKeysJob;
use App\Mail\ThreadAccessGivenMail;
use App\Models\CoOwnerRequest;
use App\Models\Thread;
use App\Models\ThreadAccessRequest;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Repositories\RepositoryPeople;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * Changes who may see a thread. Only the root thread's owner may share (or
 * any driver of a team thread nobody owns, who becomes its owner), a
 * child resolves to its root, and every change runs in one transaction on the
 * locked root row so a failure leaves visibility and share rows untouched.
 */
class ThreadSharing
{
    /**
     * @param  list<int>  $userIds
     *
     * @throws AuthorizationException
     */
    public function apply(Thread $thread, User $actor, ThreadShareMode $mode, array $userIds = []): void
    {
        $root = DB::transaction(function () use ($thread, $actor, $mode, $userIds): Thread {
            $root = $this->lockedRoot($thread);

            if (! app(ThreadAccess::class)->canShare($actor, $root)) {
                throw new AuthorizationException('Only the owner can share a thread.');
            }

            if ($mode !== ThreadShareMode::Everyone && $root->project_id !== null) {
                throw ValidationException::withMessages(['mode' => 'A project is for the whole team, and so are its threads. Take this thread out of its project first.']);
            }

            $wanted = $mode === ThreadShareMode::People
                ? array_values(User::query()->whereKey($userIds)->whereKeyNot($actor->id)->pluck('id')->all())
                : [];

            $this->assertCanOpenRepositories($root, $wanted);
            app(ConnectionSensitivity::class)->assertMayShare($root, $mode === ThreadShareMode::Everyone ? null : [$actor->id, ...$wanted]);

            $root->owner_user_id = $actor->id;

            $root->visibility = $mode === ThreadShareMode::Everyone ? ThreadVisibility::Team : ThreadVisibility::Private;
            $root->save();

            // The list a person saves leaves out who cannot open the repository now. Their share stays, for when they can again.
            $shares = ThreadShare::query()->where('thread_id', $root->id)->whereNotIn('user_id', $wanted)->get();
            $unlisted = $mode === ThreadShareMode::People ? $this->withoutAccess($root, $shares->map(fn (ThreadShare $share): int => $share->user_id)->all()) : [];
            $shares->whereNotIn('user_id', $unlisted)->each->delete();

            foreach ($wanted as $userId) {
                ThreadShare::query()->firstOrCreate(['thread_id' => $root->id, 'user_id' => $userId]);
            }

            return $root;
        });

        $this->syncSandboxKeys($root);
        $this->settleAccessRequests($root, $actor);
        ThreadPageRevision::bumpFamily($root->id);
    }

    /**
     * Shares a private thread with one more person and keeps everyone it is already shared with.
     *
     * @throws AuthorizationException
     */
    public function addPerson(Thread $thread, User $actor, User $person): void
    {
        $root = DB::transaction(function () use ($thread, $actor, $person): Thread {
            $root = $this->lockedRoot($thread);

            if (! app(ThreadAccess::class)->canShare($actor, $root)) {
                throw new AuthorizationException('Only the owner can share a thread.');
            }

            $this->assertCanOpenRepositories($root, [$person->id]);
            app(ConnectionSensitivity::class)->assertMayShare($root, [$person->id]);

            if (! app(ThreadAccess::class)->canSee($person, $root)) {
                ThreadShare::query()->firstOrCreate(['thread_id' => $root->id, 'user_id' => $person->id]);
            }

            return $root;
        });

        $this->syncSandboxKeys($root);
        $this->settleAccessRequests($root, $actor);
    }

    /**
     * Sharing does not open a repository. A share that shows the person nothing would look like it worked.
     *
     * @param  list<int>  $userIds
     *
     * @throws ValidationException
     */
    private function assertCanOpenRepositories(Thread $root, array $userIds): void
    {
        $names = User::query()->whereKey($this->withoutAccess($root, $userIds))->orderBy('name')->pluck('name');

        if ($names->isNotEmpty()) {
            throw ValidationException::withMessages(['user_ids' => $names->join(', ', ' and ') . ' cannot open the repository of this thread on GitHub, so you cannot share it with them.']);
        }
    }

    /**
     * @param  array<int, int>  $userIds
     * @return list<int> who of them cannot open the repositories of the thread
     */
    private function withoutAccess(Thread $root, array $userIds): array
    {
        $able = User::query()->whereKey($userIds);
        app(RepositoryPeople::class)->scopePeopleOfThread($able, $root);

        return array_values(array_diff($userIds, $able->pluck('id')->all()));
    }

    /**
     * Makes the person the owner of a thread that nobody owns yet, without a message to Yak.
     *
     * @return int|null who has the thread now: the person, a teammate who was faster, or the person who started it
     */
    public function claim(Thread $thread, User $actor): ?int
    {
        return DB::transaction(function () use ($thread, $actor): ?int {
            $root = $this->lockedRoot($thread);

            if (app(ThreadAccess::class)->canClaim($actor, $root)) {
                $root->update(['owner_user_id' => $actor->id]);

                // The open pages of the thread and its sub-threads still offer it to everybody.
                ThreadPageRevision::bumpFamily($root->id);
            }

            return $root->owner_user_id ?? $root->created_by_user_id;
        });
    }

    /**
     * Makes another person the owner of a thread family. Yak asks and tells the new owner in the place of the earlier one
     * from then on. Who started the thread and whose accounts a turn uses stay as they were. The earlier owner of a
     * private thread keeps access, as a person it is shared with.
     *
     * @return bool false when the person owned it already
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function assignOwner(Thread $thread, User $actor, User $owner): bool
    {
        $root = DB::transaction(function () use ($thread, $actor, $owner): ?Thread {
            $root = $this->lockedRoot($thread);

            if (! app(ThreadAccess::class)->canAssignOwner($actor, $root)) {
                throw new AuthorizationException('Only the owner can hand over a thread.');
            }

            if ($root->owner_user_id === $owner->id) {
                return null;
            }

            if ($this->withoutAccess($root, [$owner->id]) !== []) {
                throw ValidationException::withMessages(['user_id' => "{$owner->name} cannot open the repository of this thread on GitHub, so they cannot own it."]);
            }

            if ($root->isPrivate()) {
                app(ConnectionSensitivity::class)->assertMayShare($root, [$owner->id]);
            }

            $earlierOwnerId = $root->owner_user_id ?? $root->created_by_user_id;
            $formerOwnerIds = array_values(array_diff(array_unique(array_filter([...$root->former_owner_ids ?? [], $earlierOwnerId])), [$owner->id]));
            $family = Thread::query()->withoutGlobalScopes()->whereKey($root->id)->orWhere('root_thread_id', $root->id)->lockForUpdate()->get();

            foreach ($family as $member) {
                $member->update([
                    'owner_user_id' => $owner->id,
                    'open_questions' => $member->open_questions === null ? null : array_map(
                        fn (array $entry): array => in_array($entry['userId'] ?? null, $formerOwnerIds, true) ? [...$entry, 'userId' => $owner->id] : $entry,
                        $member->open_questions,
                    ),
                    ...$member->is($root) ? ['former_owner_ids' => $formerOwnerIds] : [],
                ]);
            }

            // The pull request names and assigns the responsible person. A co-owner who took that on stays. On a thread that
            // nobody started, anybody else is only the default person of the repository.
            $taskIds = YakTask::query()->withoutGlobalScopes()->whereIn('thread_id', $family->modelKeys())->pluck('id');
            $coOwnerIds = CoOwnerRequest::query()->whereIn('task_id', YakTask::query()->withoutGlobalScopes()->whereIn('thread_id', [...$family->modelKeys(), ...$this->earlierThreadIds($root)])->select('id'))->where('status', CoOwnerRequestStatus::Approved)->whereNotNull('decided_by_user_id')->pluck('decided_by_user_id');
            YakTask::query()->withoutGlobalScopes()->whereKey($taskIds)
                ->where(fn (Builder $tasks) => $tasks->whereNull('responsible_user_id')->orWhereIn('responsible_user_id', $formerOwnerIds)
                    ->when($root->created_by_user_id === null, fn (Builder $tasks) => $tasks->orWhereNotIn('responsible_user_id', $coOwnerIds)))
                ->update(['responsible_user_id' => $owner->id, 'responsible_name' => $owner->name]);

            if ($root->isPrivate()) {
                ThreadShare::query()->where('thread_id', $root->id)->where('user_id', $owner->id)->get()->each->delete();

                if ($earlierOwnerId !== null) {
                    ThreadShare::query()->firstOrCreate(['thread_id' => $root->id, 'user_id' => $earlierOwnerId]);
                }
            }

            return $root->refresh();
        });

        if ($root === null) {
            return false;
        }

        $this->syncSandboxKeys($root);
        $this->settleAccessRequests($root, $actor);
        ThreadPageRevision::bumpFamily($root->id);
        app(ThreadActions::class)->record($root, 'thread.owner_changed', $actor, ['forUser' => $owner, 'isAlwaysShown' => true]);

        return true;
    }

    /**
     * The threads that this one continues after a clear or a move, with their sub-threads: an approval stays on the task there.
     *
     * @return list<int>
     */
    private function earlierThreadIds(Thread $root): array
    {
        $ids = [];
        $id = $root->continued_from_thread_id;

        while ($id !== null && ! in_array($id, $ids, true)) {
            $ids[] = $id;
            $id = Thread::query()->withoutGlobalScopes()->whereKey($id)->value('continued_from_thread_id');
        }

        return $ids === [] ? [] : array_values(Thread::query()->withoutGlobalScopes()->whereKey($ids)->orWhereIn('root_thread_id', $ids)->pluck('id')->all());
    }

    /**
     * Closes the open access requests of everyone who can see the thread now, however they got access, and emails
     * each of them once. A mail that cannot be queued is reported and does not undo the sharing change.
     */
    public function settleAccessRequests(Thread $root, User $actor): void
    {
        $answered = ThreadAccessRequest::query()
            ->where('thread_id', $root->id)
            ->where('status', ThreadAccessRequestStatus::Pending)
            ->whereIn('user_id', app(ThreadAccess::class)->peopleWhoCanSee($root)->select('id'))
            ->get()
            ->filter(fn (ThreadAccessRequest $request): bool => ThreadAccessRequest::query()
                ->whereKey($request->id)
                ->where('status', ThreadAccessRequestStatus::Pending)
                ->update(['status' => ThreadAccessRequestStatus::Approved, 'decided_at' => now()]) === 1);

        if ($answered->isEmpty()) {
            return;
        }

        ThreadShowChanged::publish($root->id);

        foreach ($answered as $request) {
            try {
                Mail::to($request->user()->firstOrFail()->email)->queue(new ThreadAccessGivenMail($actor, $root));
            } catch (\Throwable $exception) {
                report($exception);
            }
        }
    }

    /**
     * @return array{mode: ThreadShareMode, userIds: list<int>}
     */
    public function current(Thread $thread): array
    {
        $root = Thread::query()->withoutGlobalScopes()->findOrFail($thread->root_thread_id ?? $thread->id);

        if ($root->visibility === ThreadVisibility::Team) {
            return ['mode' => ThreadShareMode::Everyone, 'userIds' => []];
        }

        $userIds = array_values(ThreadShare::query()->where('thread_id', $root->id)->orderBy('user_id')->pluck('user_id')
            ->map(fn ($id): int => (int) $id)->all());

        return ['mode' => $userIds === [] ? ThreadShareMode::OnlyMe : ThreadShareMode::People, 'userIds' => $userIds];
    }

    /**
     * Queues a key rewrite for the root and each sub-thread whose sandbox is running. A sandbox that is not running
     * is rewritten when an SSH connection wakes it. A queue that cannot take the job is reported and does not undo
     * the saved sharing change; new connections are refused for a removed person either way.
     */
    public function syncSandboxKeys(Thread $root): void
    {
        Thread::query()->withoutGlobalScopes()
            ->where('sandbox_state', ThreadSandboxState::Running->value)
            ->where(fn ($query) => $query->whereKey($root->id)->orWhere('root_thread_id', $root->id))
            ->get()
            ->each(function (Thread $thread): void {
                try {
                    // A job that runs before the change is committed would keep the old keys and the old token.
                    SyncSandboxKeysJob::dispatch($thread)->afterCommit();
                } catch (\Throwable $exception) {
                    report($exception);
                }
            });
    }

    private function lockedRoot(Thread $thread): Thread
    {
        return Thread::query()->withoutGlobalScopes()->lockForUpdate()
            ->findOrFail($thread->root_thread_id ?? $thread->id);
    }
}
