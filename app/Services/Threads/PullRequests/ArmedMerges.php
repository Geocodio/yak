<?php

namespace App\Services\Threads\PullRequests;

use App\Http\Resources\ArmedMergeData;
use App\Jobs\Threads\CheckArmedMergeJob;
use App\Models\ArmedMerge;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\ThreadEventPublisher;
use App\Services\Threads\ThreadPageRevision;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Arms, cancels and moves merges that wait for checks ({@see ArmedMerge}). Every change of state is published to the
 * thread as an `armed_merge` event, so the card in the conversation and the PR menu show the same thing, and a stop
 * reaches the person who armed it ({@see ArmedMergeNotice}). The check itself runs in {@see CheckArmedMergeJob}.
 */
class ArmedMerges
{
    /** Labels for the methods, as GitHub names them, with the word merge in each. */
    public const array METHOD_LABELS = ['squash' => 'Squash and merge', 'merge' => 'Create a merge commit', 'rebase' => 'Rebase and merge'];

    public function __construct(
        private readonly ThreadEventPublisher $events,
        private readonly ArmedMergeNotice $notice,
    ) {}

    /**
     * Arms a merge of the pull request on `$row` as `$user`. Without a head commit it waits for the next push after
     * the one the row knows, which is how Yak merges what it is about to push. An open merge of the same pull request
     * is replaced. Queues the first check at once. With `$tellsOnly` it never merges: it says when the pull request is
     * ready. `$keepsOpen` is what the person chose for the thread after the merge, null when they did not say:
     * the choice of the merge it replaces then stays. `$row` can be unsaved, for a pull request that no thread holds
     * ({@see ArmedMerge::rowWithoutThread()}).
     *
     * GitHub says only in the check whether the person may merge, so a request replaces the person's own merges and, in
     * the pull request's thread, the ones asked for there. It leaves the other ones alone: the first one that merges
     * ends the others.
     *
     * @param  'menu'|'thread'  $source
     */
    public function arm(Thread $thread, ThreadRepository $row, User $user, ?string $headSha, ?string $method, string $source, bool $tellsOnly = false, ?bool $keepsOpen = null): ArmedMerge
    {
        $method ??= RepositoryMergeSettings::defaultMethod(RepositoryMergeSettings::forPage($row->repo, $thread), $user);

        $isOutside = ! $row->exists || ! app(MergeOrder::class)->isInSet($thread, $row);

        // A merge attempt whose answer was lost can leave its choice on the row; this newer request replaces it.
        if (! $isOutside) {
            $row->forceFill(['merge_keeps_open' => null, 'merged_by_user_id' => null])->save();
        }

        $waitsForReview = false;

        $replaced = $this->waitingOn($row)->filter(fn (ArmedMerge $waiting): bool => $waiting->user_id === $user->id || (! $isOutside && $waiting->thread_repository_id === $row->id && ! $waiting->isOutside()));

        foreach ($replaced as $previous) {
            // A merge that goes on with the next push keeps waiting for the review it waited for.
            $waitsForReview = $waitsForReview || ($headSha === null && $previous->waits_for_review);
            $keepsOpen ??= $previous->keeps_open;
            $this->move($previous, 'cancelled', 'replaced', null, $user, notify: false);
        }

        $armed = ArmedMerge::query()->create([
            'thread_id' => $thread->id,
            'thread_repository_id' => $row->id,
            'repo' => $row->repo,
            'pull_request_number' => $row->pull_request_number,
            'user_id' => $user->id,
            'source' => $source,
            'head_sha' => $headSha,
            'waits_for_push_from' => $headSha === null ? $row->pull_request_head_sha : null,
            'method' => $method,
            'tells_only' => $tellsOnly,
            'keeps_open' => $keepsOpen,
            'waits_for_review' => $waitsForReview,
            'state' => 'armed',
            'armed_at' => now(),
        ]);

        $this->publish($armed);
        CheckArmedMergeJob::dispatch($armed->id);

        return $armed;
    }

    public function cancel(ArmedMerge $armed, User $by): void
    {
        if ($armed->isOpen()) {
            $this->move($armed, 'cancelled', 'by_person', null, $by, notify: false);
        }
    }

    /**
     * The open merges of the pull request that this thread or person asked for, also from before a thread held it.
     *
     * @return Collection<int, ArmedMerge>
     */
    public function askedBy(ThreadRepository $row, Thread $thread, User $person): Collection
    {
        return $this->waitingOn($row)->filter(fn (ArmedMerge $armed): bool => $armed->thread_id === $thread->id || $armed->user_id === $person->id)->values();
    }

    /**
     * Every open merge of the pull request, whichever thread's row it is linked to: another thread can hold the same
     * pull request, or can have become private since.
     *
     * @return Collection<int, ArmedMerge>
     */
    private function waitingOn(ThreadRepository $row): Collection
    {
        return ArmedMerge::query()->open()
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $named) => $named->where('repo', $row->repo)->where('pull_request_number', $row->pull_request_number))
                ->when($row->exists, fn (Builder $linked) => $linked->orWhere('thread_repository_id', $row->id)))
            ->get();
    }

    /**
     * Cancels every merge that waits on the pull request of a thread, so none that another thread asked for goes ahead
     * unseen. One without a row was asked for by somebody who may not see this thread, so its card does not say who
     * cancelled it. Returns how many it cancelled.
     */
    public function cancelAll(ThreadRepository $row, User $by): int
    {
        $linked = ArmedMerge::query()->open()->ofPullRequest($row)->get();
        $named = ArmedMerge::query()->open()->ofPullRequest(ArmedMerge::rowWithoutThread($row->repo, (int) $row->pull_request_number))->get();

        $linked->each(fn (ArmedMerge $armed) => $this->cancel($armed, $by));
        $named->each(fn (ArmedMerge $armed) => $this->move($armed, 'cancelled', 'by_person', notify: false));

        return $linked->count() + $named->count();
    }

    /**
     * Ends what waits on a pull request that was merged or closed, so its choice never reaches the next pull request of
     * the row. An `armed` one can be the merge that Yak makes right now: its own check says how it ended.
     */
    public function pullRequestEnded(ThreadRepository $row, bool $merged): void
    {
        $this->endStopped($row, $merged);
        $this->nudge([$row]);
    }

    /** The same for the merges that name the pull request without a row; nothing else in Yak may know it. */
    public function pullRequestWithoutThreadEnded(string $repoFullName, int $number, bool $merged): void
    {
        $repo = Repository::resolveFromGitHub(null, $repoFullName)->slug ?? $repoFullName;
        $this->endStopped(ArmedMerge::rowWithoutThread($repo, $number), $merged);
    }

    private function endStopped(ThreadRepository $row, bool $merged): void
    {
        foreach (ArmedMerge::query()->whereIn('state', ['paused', 'held'])->ofPullRequest($row)->get() as $armed) {
            $this->move($armed, 'cancelled', $merged ? 'merged_elsewhere' : 'closed', notify: false);
        }
    }

    /**
     * Moves an armed merge to a new state, publishes it, and tells the person who armed it about a stop.
     *
     * @param  'armed'|'paused'|'held'|'merged'|'cancelled'|'failed'  $state
     * @param  array<string, mixed>|null  $detail
     */
    public function move(ArmedMerge $armed, string $state, ?string $reason, ?array $detail = null, ?User $by = null, bool $notify = true): void
    {
        $armed->forceFill([
            'state' => $state,
            'reason' => $reason,
            'detail' => $detail,
            'resolved_at' => $state === 'armed' ? null : now(),
            'resolved_by_user_id' => $by?->id,
        ])->save();

        $this->publish($armed);

        if ($notify && $state !== 'armed' && ($state !== 'cancelled' || in_array($reason, ['expired', 'ready'], true))) {
            $this->notice->send($armed);
        }
    }

    /**
     * Pins a merge that waited for a push to the commit that was pushed; comments before now no longer count. A pull
     * request that no thread holds waited only for its first check, so there every comment since the request counts.
     */
    public function pin(ArmedMerge $armed, string $headSha): void
    {
        $armed->forceFill(['head_sha' => $headSha, 'waits_for_push_from' => null, 'armed_at' => $armed->thread_repository_id === null ? $armed->armed_at : now()])->save();
        $this->publish($armed);
    }

    /**
     * Queues a check of the merges that wait on these pull requests, after a webhook said something changed.
     *
     * @param  Collection<int, ThreadRepository>|iterable<ThreadRepository>  $rows
     */
    public function nudge(iterable $rows): void
    {
        $ids = collect($rows)->pluck('id')->all();

        if ($ids === []) {
            return;
        }

        foreach (ArmedMerge::query()->where('state', 'armed')->whereIn('thread_repository_id', $ids)->pluck('id') as $id) {
            CheckArmedMergeJob::dispatch((int) $id);
        }
    }

    /**
     * The open armed merge that each row shows, keyed by row id: the newest one asked for in the thread of the row, or
     * else the newest one that another thread asked for.
     *
     * @param  list<int>  $rowIds
     * @return Collection<int, ArmedMerge>
     */
    public function openFor(array $rowIds): Collection
    {
        return ArmedMerge::query()->open()->whereIn('thread_repository_id', $rowIds)->with(['user:id,name', 'threadRepository'])->latest('id')->get()
            ->sortBy(fn (ArmedMerge $armed): bool => $armed->isOutside())->unique('thread_repository_id')->keyBy('thread_repository_id');
    }

    public function publish(ArmedMerge $armed): void
    {
        $this->events->append($armed->thread_id, 'armed_merge', ArmedMergeData::for($armed));
        ThreadPageRevision::bump($armed->thread_id);

        // The thread that holds the pull request shows the merge in its menu.
        $holderId = $armed->threadRepository?->thread_id;

        if ($holderId !== null && $holderId !== $armed->thread_id) {
            ThreadPageRevision::bump($holderId);
        }
    }
}
