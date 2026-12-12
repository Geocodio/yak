<?php

namespace App\Services\Threads;

use App\Enums\ThreadAccessRequestStatus;
use App\Mail\ThreadAccessRequestedMail;
use App\Models\Thread;
use App\Models\ThreadAccessRequest;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Requests from teammates who opened the link of a private thread. A person
 * has at most one open request per stack, and waits a day after a decline
 * before they can ask again. Saying yes goes through {@see ThreadSharing}.
 */
class ThreadAccessRequests
{
    public function __construct(
        private readonly ThreadAccess $access,
        private readonly ThreadSharing $sharing,
    ) {}

    /**
     * What the person's request looks like to them. A request that was approved and whose access was later
     * removed counts as none, so they can ask again.
     *
     * @return 'none'|'pending'|'declined'
     */
    public function stateFor(User $user, Thread $thread): string
    {
        $request = ThreadAccessRequest::query()
            ->where('thread_id', $thread->root_thread_id ?? $thread->id)
            ->where('user_id', $user->id)
            ->first();

        return match (true) {
            $request?->status === ThreadAccessRequestStatus::Pending => 'pending',
            $request?->status === ThreadAccessRequestStatus::Declined && $request->decided_at?->isAfter(now()->subDay()) === true => 'declined',
            default => 'none',
        };
    }

    /**
     * Records the request and emails the owner. Does nothing when the person can already see the thread, has an open
     * request, was declined within the last day, or when nobody owns the thread.
     */
    public function ask(User $user, Thread $thread): void
    {
        $owner = User::query()->find($thread->effectiveOwnerUserId());

        if ($owner === null) {
            return;
        }

        $root = DB::transaction(function () use ($user, $thread): ?Thread {
            $root = Thread::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($thread->root_thread_id ?? $thread->id);

            if ($this->access->canSee($user, $root) || $this->stateFor($user, $root) !== 'none') {
                return null;
            }

            ThreadAccessRequest::query()->updateOrCreate(
                ['thread_id' => $root->id, 'user_id' => $user->id],
                ['status' => ThreadAccessRequestStatus::Pending, 'decided_at' => null],
            );

            return $root;
        });

        if ($root === null) {
            return;
        }

        ThreadShowChanged::publish($root->id);

        // The owner also sees the request in Yak, so a mail that cannot be queued does not undo it.
        try {
            Mail::to($owner->email)->queue(new ThreadAccessRequestedMail($user, $root));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * @throws AuthorizationException
     */
    public function approve(ThreadAccessRequest $request, User $actor): void
    {
        if ($request->status === ThreadAccessRequestStatus::Pending) {
            $this->sharing->addPerson($request->thread()->firstOrFail(), $actor, $request->user()->firstOrFail());
        }
    }

    public function decline(ThreadAccessRequest $request): void
    {
        $declined = ThreadAccessRequest::query()
            ->whereKey($request->id)
            ->where('status', ThreadAccessRequestStatus::Pending)
            ->update(['status' => ThreadAccessRequestStatus::Declined, 'decided_at' => now()]);

        if ($declined === 1) {
            ThreadShowChanged::publish($request->thread_id);
        }
    }

    /**
     * The open requests the viewer can decide on, oldest first. Empty for anyone but the owner.
     *
     * @return Collection<int, ThreadAccessRequest>
     */
    public function openFor(User $viewer, Thread $thread): Collection
    {
        if (! $this->access->isOwner($viewer, $thread)) {
            return new Collection;
        }

        return ThreadAccessRequest::query()
            ->with('user')
            ->where('thread_id', $thread->root_thread_id ?? $thread->id)
            ->where('status', ThreadAccessRequestStatus::Pending)
            ->orderBy('updated_at')
            ->orderBy('id')
            ->get();
    }
}
