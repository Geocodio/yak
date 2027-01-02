<?php

namespace App\Services\Threads;

use App\Enums\ThreadVisibility;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use App\Services\Repositories\RepositoryPeople;
use Illuminate\Database\Eloquent\Builder;

/**
 * The one place that decides who may see or drive a thread. A sub-thread is
 * as visible as its root, and a private thread is visible to its owner only,
 * admins included. Nobody sees a thread that works in a repository they cannot
 * open on GitHub, whoever shared it with them.
 */
class ThreadAccess
{
    public function canSee(?User $user, Thread $thread): bool
    {
        if ($user === null || ! app(RepositoryPeople::class)->canSeeThread($user, $thread)) {
            return false;
        }

        if ($thread->effectiveVisibility() === ThreadVisibility::Team) {
            return true;
        }

        return $this->isOwner($user, $thread) || ThreadShare::query()
            ->where('thread_id', $thread->root_thread_id ?? $thread->id)
            ->where('user_id', $user->id)
            ->exists();
    }

    /**
     * Everyone who can see the thread: the whole team for a team thread, the owner and the people it is shared with
     * for a private one, in both cases only who can open its repositories. `canSee` keeps a faster path for one person; both answer the same.
     *
     * @return Builder<User>
     */
    public function peopleWhoCanSee(Thread $thread): Builder
    {
        $people = User::query();
        app(RepositoryPeople::class)->scopePeopleOfThread($people, $thread);

        if ($thread->effectiveVisibility() === ThreadVisibility::Team) {
            return $people;
        }

        $ownerId = $thread->effectiveOwnerUserId();

        return $people->where(fn (Builder $allowed) => $allowed
            ->whereIn('id', ThreadShare::query()->where('thread_id', $thread->root_thread_id ?? $thread->id)->select('user_id'))
            ->when($ownerId !== null, fn (Builder $query) => $query->orWhere('id', $ownerId)));
    }

    /**
     * Whoever can see a thread can take part in it. Only sharing stays with the owner.
     */
    public function canDrive(?User $user, Thread $thread): bool
    {
        return $this->canSee($user, $thread);
    }

    /**
     * Opening a shared file to the whole team: any teammate on a team thread, the owner alone on a
     * private one, because it changes who can read the thread's content.
     */
    public function canPublishFiles(?User $user, Thread $thread): bool
    {
        if ($thread->effectiveVisibility() === ThreadVisibility::Team) {
            return $this->canDrive($user, $thread);
        }

        return $this->isOwner($user, $thread);
    }

    /**
     * Confirming that a private thread goes to GitHub: its owner alone, for the whole family. After that, and on a team
     * thread, anyone who can drive it.
     */
    public function canPublish(?User $user, Thread $thread): bool
    {
        return ThreadPublishGuard::waitsForOwner($thread) ? $this->isOwner($user, $thread) : $this->canDrive($user, $thread);
    }

    /**
     * The owner may share; so may anyone who can drive a team thread nobody owns yet.
     */
    public function canShare(?User $user, Thread $thread): bool
    {
        if ($this->isOwner($user, $thread)) {
            return true;
        }

        return $thread->effectiveOwnerUserId() === null
            && $thread->effectiveVisibility() === ThreadVisibility::Team
            && $this->canDrive($user, $thread);
    }

    /**
     * A thread that Yak started and that nobody owns yet. A thread that a person started is theirs, also while no
     * owner is stored.
     */
    public function canClaim(?User $user, Thread $thread): bool
    {
        $root = $thread->rootThread();

        return $root->owner_user_id === null && $root->created_by_user_id === null && $this->canShare($user, $root);
    }

    /**
     * Handing the thread to somebody else: its owner, or its starter while no owner is stored. Anybody who can share a
     * team thread may do it for one that belongs to nobody.
     */
    public function canAssignOwner(?User $user, Thread $thread): bool
    {
        $root = $thread->rootThread();
        $ownerId = $root->owner_user_id ?? $root->created_by_user_id;

        return $ownerId === null ? $this->canShare($user, $root) : $user?->id === $ownerId && $this->canSee($user, $root);
    }

    public function isOwner(?User $user, Thread $thread): bool
    {
        return $user !== null && $thread->effectiveOwnerUserId() === $user->id;
    }

    /**
     * Keeps the threads the user may see. A thread's root row decides: the
     * thread itself when it has no root.
     *
     * @param  Builder<covariant Thread>  $query
     * @return Builder<covariant Thread>
     */
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        if ($user === null) {
            return $query->whereRaw('1 = 0');
        }

        $table = $query->getModel()->getTable();
        app(RepositoryPeople::class)->scopeThreadFamilies($query, $table, $user);

        return $query->whereNotExists(fn ($hidden) => $hidden
            ->selectRaw('1')
            ->from('threads as visibility_root')
            ->whereRaw("visibility_root.id = coalesce({$table}.root_thread_id, {$table}.id)")
            ->where('visibility_root.visibility', ThreadVisibility::Private->value)
            ->where(fn ($owner) => $owner
                ->whereNull('visibility_root.owner_user_id')
                ->orWhere('visibility_root.owner_user_id', '!=', $user->id))
            ->whereNotExists(fn ($shared) => $shared
                ->selectRaw('1')
                ->from('thread_shares')
                ->whereColumn('thread_shares.thread_id', 'visibility_root.id')
                ->where('thread_shares.user_id', $user->id)));
    }
}
