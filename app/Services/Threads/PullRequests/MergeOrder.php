<?php

namespace App\Services\Threads\PullRequests;

use App\Jobs\Threads\RefreshSiblingBlocksJob;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\ThreadAccess;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The suggested order to merge a thread's pull requests. Informational only.
 */
class MergeOrder
{
    /**
     * The threads whose pull requests form one set: the thread alone, or the
     * root and its repo children when the stack fanned out to other repos. A sub-thread that works in the root's own
     * repository merges by itself, so it is a set of its own.
     *
     * @return list<int>
     */
    public function setThreadIds(Thread $thread): array
    {
        $root = $thread->rootThread();
        $repoChildIds = Thread::query()->withoutGlobalScopes()
            ->where('root_thread_id', $root->id)
            ->where('repo', '!=', $root->repo)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();

        $stackIds = [$root->id, ...$repoChildIds];

        return $repoChildIds === [] || ! in_array($thread->id, $stackIds, true) ? [$thread->id] : $stackIds;
    }

    public function isInSet(Thread $thread, ThreadRepository $row): bool
    {
        return in_array($row->thread_id, $this->setThreadIds($thread), true);
    }

    /**
     * @return Collection<int, ThreadRepository>
     */
    public function forThread(Thread $thread): Collection
    {
        return ThreadRepository::query()
            ->whereIn('thread_id', $this->setThreadIds($thread))
            ->where('role', '!=', 'context')
            ->whereNotNull('pull_request_url')
            ->orderByRaw('merge_position is null, merge_position')
            ->orderBy('id')
            ->get();
    }

    /**
     * The pull requests that the merge menu of a thread lists and merges, in merge order: its set and, on a main thread,
     * those of the sub-threads that work in its own repository.
     *
     * @return Collection<int, ThreadRepository>
     */
    public function forMenu(Thread $thread): Collection
    {
        $set = $this->forThread($thread);

        if (! $thread->isRoot()) {
            return $set;
        }

        // A sub-thread can work on a pull request that the set lists already.
        $others = ThreadRepository::query()
            ->whereIn('thread_id', Thread::query()->withoutGlobalScopes()->where('root_thread_id', $thread->id)->where('repo', $thread->repo)->select('id'))
            ->where('role', '!=', 'context')
            ->whereNotNull('pull_request_url')
            ->whereNotIn('pull_request_url', $set->pluck('pull_request_url'))
            ->orderBy('id')
            ->get()
            ->unique('pull_request_url');

        return $set->concat($others)->sortBy(fn (ThreadRepository $row): array => [$row->merge_position ?? PHP_INT_MAX, $row->id])->values();
    }

    /**
     * The thread that works on a pull request of this menu: the sub-thread, when that works in the main thread's own repository.
     */
    public function threadOf(Thread $thread, int $rowId): Thread
    {
        $row = $this->forMenu($thread)->firstWhere('id', $rowId);

        return $row === null || $row->thread_id === $thread->id ? $thread : Thread::query()->withoutGlobalScopes()->findOrFail($row->thread_id);
    }

    /**
     * The repository rows of the whole family in merge order, rows without a pull request included.
     * A sub-thread that works on its parent's branch has no pull request of its own, so its rows are left out until one opens.
     * With a viewer, the rows of threads that person cannot open are left out.
     *
     * @return Collection<int, ThreadRepository>
     */
    public function forStack(Thread $thread, ?User $viewer = null): Collection
    {
        $rootId = $thread->rootThread()->id;
        $threads = Thread::query()->withoutGlobalScopes()->where(fn ($query) => $query->whereKey($rootId)->orWhere('root_thread_id', $rootId));
        $rows = ThreadRepository::query()
            ->whereIn('thread_id', ($viewer === null ? clone $threads : app(ThreadAccess::class)->scopeVisibleTo(clone $threads, $viewer))->select('threads.id'))
            ->where('role', '!=', 'context')
            ->orderByRaw('merge_position is null, merge_position')
            ->orderBy('id')
            ->get();

        // The root thread's rows always stay, so the family is read only when a sub-thread has a row without a pull request.
        if ($rows->doesntContain(fn (ThreadRepository $row): bool => $row->pull_request_url === null && $row->thread_id !== $rootId)) {
            return $rows;
        }

        $family = $threads->get(['id', 'parent_thread_id', 'repo', 'opens_pull_request'])->keyBy('id');

        return $rows->filter(fn (ThreadRepository $row): bool => $row->pull_request_url !== null || $this->opensOwnPullRequest($family->get($row->thread_id), $family))->values();
    }

    /**
     * @param  SupportCollection<int, Thread>  $family
     */
    private function opensOwnPullRequest(?Thread $thread, SupportCollection $family): bool
    {
        if ($thread === null || $thread->parent_thread_id === null || $thread->opens_pull_request) {
            return true;
        }

        return $family->get($thread->parent_thread_id)?->repo !== $thread->repo;
    }

    /**
     * @param  list<int>  $orderedRowIds
     *
     * @throws ValidationException
     */
    public function set(Thread $thread, array $orderedRowIds): void
    {
        $given = collect($orderedRowIds)->sort()->values()->all();
        $isWhole = fn (Collection $rows): bool => $given === $rows->pluck('id')->sort()->values()->all();

        // The agent orders the set of the thread, and a page all that its menu lists.
        if (! $isWhole($this->forThread($thread)) && ! $isWhole($this->forMenu($thread))) {
            throw ValidationException::withMessages(['order' => 'The order must list each pull request of this thread exactly once.']);
        }

        DB::transaction(function () use ($orderedRowIds): void {
            foreach ($orderedRowIds as $index => $rowId) {
                ThreadRepository::query()->whereKey($rowId)->update(['merge_position' => $index + 1]);
            }
        });

        RefreshSiblingBlocksJob::dispatch($thread->id);
    }

    /**
     * Rows without a position take the next ones, in the order they opened.
     */
    public function assignDefault(Thread $thread): void
    {
        $rows = $this->forThread($thread);
        $next = (int) $rows->max('merge_position');

        foreach ($rows->whereNull('merge_position')->sortBy('id') as $row) {
            $row->forceFill(['merge_position' => ++$next])->save();
        }
    }
}
