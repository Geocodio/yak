<?php

namespace App\Services\Threads\ExistingWork;

use App\Enums\RepositoryRole;
use App\Enums\TaskMode;
use App\Enums\ThreadStatus;
use App\Http\Resources\ThreadUnavailableData;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\ThreadAccess;
use Illuminate\Support\Collection;

/**
 * Finds the open threads that already work on a pull request or a branch. A thread the person may not see gives its
 * owner and nothing else, as the page of a private thread does.
 *
 * @phpstan-type ExistingThread array{id: string, isVisible: bool, title: ?string, lastActiveAt: ?string, owner: ?array{name: string, firstName: string}, request: string}
 */
class ExistingWorkThreads
{
    public function __construct(private readonly ThreadAccess $access, private readonly RepositoryPeople $people) {}

    /**
     * @param  list<int>  $numbers
     * @param  list<string>  $branches
     * @return array{pullRequests: array<int, ExistingThread>, branches: array<string, ExistingThread>}
     */
    public function find(User $viewer, string $repo, array $numbers, array $branches): array
    {
        // Who may not open the repository learns nothing about the work in it, not even that a thread exists.
        if (! $this->people->canSeeSlug($viewer, $repo)) {
            return ['pullRequests' => [], 'branches' => []];
        }

        $open = Thread::query()->withoutGlobalScopes()->where('status', ThreadStatus::Open)->select('id');

        $rows = ThreadRepository::query()
            ->where('repo', $repo)
            ->where('role', '!=', RepositoryRole::Context)
            ->whereIn('thread_id', $open)
            ->where(fn ($query) => $query->whereIn('pull_request_number', $numbers)->orWhereIn('branch', $branches))
            ->toBase()
            ->get(['thread_id', 'pull_request_number as number', 'branch']);

        // The thread of a `/yak` comment has the pull request on its task only.
        $tasks = YakTask::query()->withoutGlobalScopes()
            ->where('repo', $repo)
            ->where('mode', '!=', TaskMode::Review)
            ->whereIn('thread_id', $open)
            ->where(fn ($query) => $query->whereIn('pr_number', $numbers)->orWhereIn('branch_name', $branches))
            ->toBase()
            ->get(['thread_id', 'pr_number as number', 'branch_name as branch']);

        $links = $rows->concat($tasks);
        $threads = Thread::query()->withoutGlobalScopes()->with('root')
            ->whereKey($links->pluck('thread_id')->unique())
            ->get()
            // The one the person can open comes first, then the one that was active last.
            ->sortByDesc(fn (Thread $thread): array => [$this->access->canSee($viewer, $thread), $thread->last_activity_at?->getTimestamp() ?? 0, $thread->id]);

        return [
            'pullRequests' => $this->byKey($viewer, $threads, $links->whereIn('number', $numbers), 'number'),
            'branches' => $this->byKey($viewer, $threads, $links->whereIn('branch', $branches), 'branch'),
        ];
    }

    /**
     * @param  Collection<int, Thread>  $threads  the best one first
     * @param  Collection<int, \stdClass>  $links
     * @return array<array-key, ExistingThread>
     */
    private function byKey(User $viewer, Collection $threads, Collection $links, string $key): array
    {
        return $links->groupBy($key)
            ->map(fn (Collection $group): ?Thread => $threads->first(fn (Thread $thread): bool => $group->contains('thread_id', $thread->id)))
            ->filter()
            ->map(fn (Thread $thread): array => $this->describe($viewer, $thread))
            ->all();
    }

    /**
     * @return ExistingThread
     */
    private function describe(User $viewer, Thread $thread): array
    {
        if ($this->access->canSee($viewer, $thread)) {
            return ['id' => $thread->public_id, 'isVisible' => true, 'title' => $thread->title, 'lastActiveAt' => ($thread->last_activity_at ?? $thread->updated_at)?->toIso8601String(), 'owner' => null, 'request' => 'none'];
        }

        $hidden = ThreadUnavailableData::for($viewer, $thread);

        return ['id' => $thread->public_id, 'isVisible' => false, 'title' => null, 'lastActiveAt' => null, 'owner' => $hidden['owner'], 'request' => $hidden['request']];
    }
}
