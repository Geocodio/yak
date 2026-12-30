<?php

namespace App\Services\Threads;

use App\Enums\RepositoryRole;
use App\Enums\TaskStatus;
use App\Enums\ThreadStatus;
use App\Http\Resources\ThreadQuestionData;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadPlanPart;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Why a thread and its sub-threads must stay open: an open pull request, or anything that can still bring work, such as
 * a part that waits for a place, for CI or for a person. Every close that no person asked for goes through this answer.
 */
class ThreadFamilyWork
{
    /**
     * Whether a merge leaves the family open although no work is under way: the person who merged last chose so, or
     * chose nothing and the agent says that more is to do.
     */
    public function isKeptOpenAfterMerge(Thread $thread): bool
    {
        return $this->lastMerged($thread)->merge_keeps_open ?? filled($thread->rootThread()->remaining_work);
    }

    /**
     * The main threads whose person chose at the last merge of the family that the thread stays open.
     *
     * @param  Collection<int, Thread>  $roots
     * @return list<int>
     */
    public static function keptOpenByPerson(Collection $roots): array
    {
        $rootIds = $roots->map(fn (Thread $root): int => $root->id)->all();

        if ($rootIds === []) {
            return [];
        }

        return array_values(ThreadRepository::query()
            ->join('threads as members', 'members.id', '=', 'thread_repositories.thread_id')
            ->where(fn (Builder $family) => $family->whereIn('members.id', $rootIds)->orWhereIn('members.root_thread_id', $rootIds))
            ->where('pull_request_state', 'merged')
            ->orderBy('pull_request_closed_at')
            ->orderBy('thread_repositories.id')
            ->selectRaw('coalesce(members.root_thread_id, members.id) as root_id, merge_keeps_open')
            ->get()
            // The last merge of a family wins.
            ->keyBy('root_id')
            ->filter(fn (ThreadRepository $merged): bool => $merged->merge_keeps_open === true)
            ->keys()->map(fn (mixed $id): int => (int) $id)->all());
    }

    /**
     * The repository row whose pull request was merged last in the family.
     */
    public function lastMerged(Thread $thread): ?ThreadRepository
    {
        return ThreadRepository::query()
            ->whereIn('thread_id', $this->family($thread)->pluck('id'))
            ->where('pull_request_state', 'merged')
            ->orderByDesc('pull_request_closed_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Whether a pull request of the family was closed without a merge after this one was merged.
     */
    public function closedOneAfter(ThreadRepository $merged, Thread $thread): bool
    {
        return ThreadRepository::query()
            ->whereIn('thread_id', $this->family($thread)->pluck('id'))
            ->where('role', '!=', RepositoryRole::Context)
            ->where('pull_request_state', 'closed')
            ->where('pull_request_closed_at', '>', $merged->pull_request_closed_at)
            ->exists();
    }

    /**
     * Work that the agent names now is newer than a choice to close at an earlier merge, so the thread stays open. It waits
     * for a message, because the person did not choose to go on. The choice for a pull request
     * that is not merged yet stays: the person makes it with the merge that is under way.
     */
    public function forgetChoicesToClose(Thread $thread): void
    {
        ThreadRepository::query()
            ->whereIn('thread_id', $this->family($thread)->pluck('id'))
            ->where('pull_request_state', 'merged')
            ->where('merge_keeps_open', false)
            ->update(['merge_keeps_open' => null, 'merge_waits_for_message' => true]);
    }

    /**
     * A sentence that names the work, or null when nothing keeps the family open.
     *
     * @param  list<string>  $mergingUrls  pull requests to leave out, for what still holds once they are merged
     */
    public function reasonToStayOpen(Thread $thread, array $mergingUrls = []): ?string
    {
        $family = $this->family($thread);
        $familyIds = array_values(array_map('intval', $family->pluck('id')->all()));

        $openPullRequests = $this->openPullRequestUrls($familyIds)->diff($mergingUrls)->count();

        if ($openPullRequests > 0) {
            return $openPullRequests === 1 ? 'A pull request is still open.' : "{$openPullRequests} pull requests are still open.";
        }

        $openMembers = $family->filter(fn (Thread $member): bool => $member->status === ThreadStatus::Open);
        $openIds = array_values(array_map('intval', $openMembers->pluck('id')->all()));

        if ($this->hasPushedWorkWithoutPullRequest($openIds)) {
            return 'Pushed changes have no pull request yet.';
        }

        if ($openMembers->contains(fn (Thread $member): bool => $member->unpushed_commits_error !== null && ! $member->isWorkspaceOnly())) {
            return 'Commits are not pushed yet.';
        }

        if ($this->hasOpenQuestion($openMembers)) {
            return 'A question is waiting for an answer.';
        }

        // A merge stops the turn that fixes the review of its own pull request.
        $stoppedByMerge = $mergingUrls === [] ? collect() : ThreadRepository::query()->whereIn('thread_id', $openIds)->whereIn('pull_request_url', $mergingUrls)->whereNotNull('review_fix_run_id')->pluck('review_fix_run_id');

        if (TaskRun::query()->whereIn('thread_id', $openIds)->whereNotIn('id', $stoppedByMerge)->whereIn('turn_state', ThreadTurns::ACTIVE_STATES)->exists()) {
            return 'A turn is running or waits for its start.';
        }

        if ($this->hasWaitingRequest($openMembers)) {
            return 'A request is waiting to run.';
        }

        if ($openMembers->contains(fn (Thread $member): bool => $member->queued_for_slot_at !== null || $member->start_requested_at !== null)) {
            return 'A sub-thread is waiting for its start.';
        }

        $root = $openMembers->first(fn (Thread $member): bool => $member->isRoot());

        if ($root?->plan?->currentParts()->contains(fn (ThreadPlanPart $part): bool => $part->child_thread_id === null) === true) {
            return 'A part of the plan has not started yet.';
        }

        if ($this->hasUnfinishedTask($openMembers, $mergingUrls)) {
            return 'The work of a turn is not finished yet.';
        }

        return null;
    }

    /**
     * Pull requests of the thread's whole family that are neither merged nor closed.
     *
     * @param  list<string>  $exceptUrls
     */
    public function openPullRequestCount(Thread $thread, array $exceptUrls = []): int
    {
        return $this->openPullRequestUrls(array_values(array_map('intval', $this->family($thread)->pluck('id')->all())))->diff($exceptUrls)->count();
    }

    /**
     * Whether one thread (not its family) has a pull request that is neither merged nor closed.
     */
    public function hasOpenPullRequest(Thread $thread): bool
    {
        return $this->openPullRequestUrls([$thread->id])->isNotEmpty();
    }

    /**
     * @return Collection<int, Thread>
     */
    private function family(Thread $thread): Collection
    {
        $rootId = $thread->root_thread_id ?? $thread->id;

        return Thread::query()->withoutGlobalScopes()
            ->where(fn (Builder $family) => $family->where('id', $rootId)->orWhere('root_thread_id', $rootId))
            ->get();
    }

    /**
     * @param  list<int>  $threadIds
     * @return Collection<int, string>
     */
    private function openPullRequestUrls(array $threadIds): Collection
    {
        $rows = ThreadRepository::query()
            ->whereIn('thread_id', $threadIds)
            ->where('role', '!=', 'context')
            ->where('repo', '!=', Repository::WORKSPACE_SLUG)
            ->whereNotNull('pull_request_url')
            ->where(fn (Builder $open) => $open->whereNull('pull_request_state')->orWhereNotIn('pull_request_state', ['merged', 'closed']))
            ->pluck('pull_request_url');

        $tasks = YakTask::query()
            ->whereIn('thread_id', $threadIds)
            ->whereNotNull('pr_url')
            ->whereNull('pr_merged_at')
            ->whereNull('pr_closed_at')
            ->pluck('pr_url');

        return $rows->merge($tasks)->unique()->values();
    }

    /**
     * @param  list<int>  $threadIds
     */
    private function hasPushedWorkWithoutPullRequest(array $threadIds): bool
    {
        return ThreadRepository::query()
            ->whereIn('thread_id', $threadIds)
            ->where('role', '!=', 'context')
            ->where('repo', '!=', Repository::WORKSPACE_SLUG)
            ->whereNotNull('last_pushed_sha')
            ->whereNull('pull_request_state')
            ->whereNull('pull_request_url')
            ->exists();
    }

    /**
     * Reads the last task of every thread at once; only a task with a question is looked at more closely.
     *
     * @param  Collection<int, Thread>  $threads
     */
    private function hasOpenQuestion(Collection $threads): bool
    {
        if ($threads->contains(fn (Thread $member): bool => filled($member->open_questions))) {
            return true;
        }

        $asking = $this->tasksOf($threads, 'max')->filter(fn (YakTask $task): bool => $task->hasOpenQuestion())->pluck('thread_id');

        return $threads->whereIn('id', $asking)->contains(fn (Thread $member): bool => ThreadQuestionData::for($member) !== null);
    }

    /**
     * The first (`min`) or the last (`max`) task of each thread, in one query.
     *
     * @param  Collection<int, Thread>  $threads
     * @param  'min'|'max'  $end
     * @return Collection<int, YakTask>
     */
    private function tasksOf(Collection $threads, string $end): Collection
    {
        return YakTask::query()->whereIn('id', YakTask::query()->selectRaw("{$end}(id)")->whereIn('thread_id', $threads->pluck('id'))->groupBy('thread_id'))->get();
    }

    /**
     * Whether a task waits for CI or a person, or its turn ended and the finisher has not settled it yet. Work whose
     * pull request was merged or closed is over. The main thread may ask this at the end of its own turn, when its task
     * still counts as running, so only a sub-thread's running task holds the family.
     *
     * @param  Collection<int, Thread>  $threads
     * @param  list<string>  $mergingUrls
     */
    private function hasUnfinishedTask(Collection $threads, array $mergingUrls): bool
    {
        $waiting = [TaskStatus::AwaitingCi, TaskStatus::Retrying, TaskStatus::AwaitingCoOwner, TaskStatus::AwaitingClarification];

        return YakTask::query()
            ->whereIn('thread_id', $threads->pluck('id'))
            ->whereNull('pr_merged_at')
            ->whereNull('pr_closed_at')
            ->where(fn (Builder $query) => $query->whereNull('pr_url')->orWhereNotIn('pr_url', $mergingUrls))
            ->where(fn (Builder $query) => $query->whereIn('status', $waiting)
                ->orWhere(fn (Builder $ended) => $ended
                    ->whereIn('thread_id', $threads->filter(fn (Thread $member): bool => $member->isChild())->pluck('id'))
                    ->whereIn('status', [TaskStatus::Pending, TaskStatus::Running])
                    ->whereHas('runs')))
            ->exists();
    }

    /**
     * Messages wait on the root of a thread's first task, so one query finds the threads that have some.
     *
     * @param  Collection<int, Thread>  $threads
     */
    private function hasWaitingRequest(Collection $threads): bool
    {
        $rootIds = $this->tasksOf($threads, 'min')->mapWithKeys(fn (YakTask $task): array => [(int) $task->thread_id => $task->rootTask()->id]);
        $waiting = PendingSteeringMessage::query()->whereIn('root_task_id', $rootIds->unique()->values())->queuedRequests()->pluck('root_task_id');

        return $threads->whereIn('id', $rootIds->intersect($waiting)->keys())
            ->contains(fn (Thread $member): bool => PendingSteeringMessage::queuedRequestsFor($member)->reorder()->exists());
    }
}
