<?php

namespace App\Services\Threads;

use App\Enums\CoOwnerRequestStatus;
use App\Enums\NeedsYouReason;
use App\Enums\PublicTextCheckKind;
use App\Enums\PublicTextCheckState;
use App\Enums\RepositoryRole;
use App\Enums\ReviewState;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadAccessRequestStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadListFilter;
use App\Enums\ThreadListStatus;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadSource;
use App\Enums\ThreadState;
use App\Enums\ThreadVisibility;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Http\Resources\Redesign\PullRequestLinkData;
use App\Http\Resources\ReviewStatusData;
use App\Http\Resources\ThreadOriginData;
use App\Http\Resources\ThreadReviewsData;
use App\Models\ActionRun;
use App\Models\CoOwnerRequest;
use App\Models\PublicTextCheck;
use App\Models\Repository;
use App\Models\Scopes\VisibleThreadScope;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadAccessRequest;
use App\Models\ThreadAgent;
use App\Models\ThreadPlanPart;
use App\Models\ThreadRepository;
use App\Models\ThreadStar;
use App\Models\ThreadTurnMessage;
use App\Models\ThreadView;
use App\Models\User;
use App\Models\YakTask;
use App\Services\DeployDrain;
use App\Services\Stacks\SubThreadState;
use App\Services\Threads\ExistingWork\OpenWorkList;
use App\Services\Threads\PullRequests\ConflictFixes;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Walkthroughs\WalkthroughTurn;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The sidebar's thread list: open root threads the viewer may see (closed ones
 * under the Closed filter), the viewer's starred ones pinned first, then those
 * that need the viewer, each with its sub-threads nested underneath.
 *
 * A sub-thread row also has `name: string` (the short name of its part of the work), `state` and `stateText` (its state on the plan board, {@see SubThreadState}), `stackState: 'closed'|'failed'|'done'|'queued'|'starting'|'working'|'waiting'`,
 * `takenOver: bool`, `reviewKind: 'brief'|'message'` (only while a person has to read a text before it reaches the sub-thread) and `canClose: bool` (whether the sub-thread is open and the viewer may close it, as the close route decides); a root row has none of them.
 *
 * With `withSidebarExtras`, each pull request of a row also has `review`: the glyph of its review (`array{tone: 'fail'|'warn'|'ok'|null, mustFix: int, activity: 'running'|'held'|'limit'|null}`), or null when there is nothing to show. An open root row also has `startedAt: ?string`, which open threads are sorted by.
 *
 * A row is `array{id: string, title: string, repo: string, status: string, isQueued: bool,
 * needsYouReason: ?string, needsYouLabel: ?string, needsYouDetail: ?string, isPausedForUpdate: bool, isPrivate: bool, isShared: bool,
 * isUnattended: bool, isStarred: bool, canDelete: bool, isUnread: bool, ownerInitials: ?string,
 * source: array{key: string, label: string, reference: ?string, url: ?string}, starter: array{key: string, name: string, avatarUrl: ?string}, lastActivityAt: ?string, group: 'today'|'this_week'|'older',
 * children: list<array<string, mixed>>, review?: array{state: string, pullRequests: list<array{repo: string, number: int, url: string, isDraft: bool, mergeableState: string|null, ciStatus: string|null, approvedByViewer: bool}>, blockedLabel: 'Conflicts'|'CI failing'|'No answer from CI'|null, isCiPassing: bool, hasNewCommitsSinceApproval: bool, otherApprovals: int}}` (`review` only on the Review tab).
 *
 * @phpstan-import-type PullRequestLink from PullRequestLinkData
 * @phpstan-import-type SubThread from SubThreadState
 * @phpstan-import-type Wait from ThreadWaits
 * @phpstan-import-type PullRequestFacts from ThreadStateRule
 * @phpstan-import-type ReviewRow from ThreadReviews
 *
 * The facets count the tab's rows; a picked source or starter without rows is appended with count 0.
 */
class ThreadList
{
    public const LIKE_ESCAPE = '!';

    /** The label of a thread whose latest task failed; a new task in the thread clears it. */
    private const FAILED_LABEL = 'Failed';

    private const REVIEW_COLUMNS = 'id,thread_id,repo,role,pull_request_state,pull_request_number,pull_request_url,pull_request_is_draft,pull_request_reviews,pull_request_mergeable_state,pull_request_opened_at,pull_request_head_sha,ci_status,ci_finished_at,merge_position,additions,deletions,changed_files,conflict_fix_state,conflict_fix_run_id';

    /** The columns a row needs for its pull request numbers, without the review data. */
    private const ROW_COLUMNS = self::REVIEW_COLUMNS . ',pull_request_requested_reviewers,pull_request_reviewed_marks,base_has_required_checks';

    /**
     * @param  list<string>  $sources
     * @param  list<string>  $starters
     * @param  list<string>  $repos
     * @param  bool  $withReviewCount  false for callers that discard `reviewCount`, which skips its queries
     * @param  bool  $withSidebarExtras  true only for the web sidebar, which alone shows `merged` and `unthreadedPullRequests`
     * @return array{starred: list<array<string, mixed>>, needsYou: list<array<string, mixed>>, threads: list<array<string, mixed>>, needsYouCount: int, reviewCount: int, review?: array{needsGitHubLink: bool, backToYou: list<array<string, mixed>>, notReviewed: list<array<string, mixed>>, withYak: list<array<string, mixed>>, approved: list<array<string, mixed>>}, hasAnyThreads: bool, facets: array{sources: list<array{key: string, label: string, count: int}>, starters: list<array{key: string, name: string, avatarUrl: ?string, count: int}>, repos: list<array{key: string, count: int, workingCount: int}>}, attentionCount: int, grouping: string, collapsedGroups: list<string>, merged?: list<array<string, mixed>>, unthreadedPullRequests?: array<string, mixed>}
     */
    public static function for(User $user, ThreadListFilter $filter = ThreadListFilter::Mine, ?string $search = null, array $sources = [], array $starters = [], bool $withReviewCount = true, array $repos = [], bool $withSidebarExtras = false): array
    {
        // The Review tab lists every open pull request, whatever the state of its thread.
        $status = match ($filter) {
            ThreadListFilter::Closed => 'closed',
            ThreadListFilter::Review => null,
            default => 'open',
        };
        $searchText = trim($search ?? '');
        $roots = self::rootsQuery($user, $status, $filter === ThreadListFilter::Review)
            // Only the web sidebar drops a closing thread; the apps show it as `closing`.
            ->when($withSidebarExtras && $status === 'open', fn (Builder $query) => self::withoutClosing($query))
            ->when($filter === ThreadListFilter::Mine, fn (Builder $query) => $query->where(fn (Builder $query) => self::mine($query, $user)->orWhere(fn (Builder $query) => self::asksForReviewFrom($query, $user))))
            ->when($filter === ThreadListFilter::Review, fn (Builder $query) => $query->where(fn (Builder $query) => self::mine($query, $user))->where(fn (Builder $query) => self::withOpenPullRequest($query)))
            ->when($filter === ThreadListFilter::StartedByYak, fn (Builder $query) => $query->whereNull('created_by_user_id'))
            ->when($searchText !== '', fn (Builder $query) => self::matching($query, $user, $status, $searchText))
            // Open threads keep their place in the sidebar while they work. Elsewhere the latest activity comes first, and a
            // thread nobody has acted on yet is as old as its creation.
            ->orderByRaw($withSidebarExtras && $status === 'open' ? 'created_at desc' : 'coalesce(last_activity_at, created_at) desc')
            ->orderByDesc('id')
            ->get();

        $isOtherTab = $filter !== ThreadListFilter::Mine || $searchText !== '';
        $mineRoots = $isOtherTab && $status === 'open' && $filter !== ThreadListFilter::Review ? self::mineRoots($user) : null;
        // Mine threads the tab does not list are built in the same pass as the tab, so the badge needs no second one.
        $extraRoots = $mineRoots?->reject(fn (Thread $mine): bool => $roots->contains('id', $mine->id))->values() ?? collect();
        $builtRows = self::rows($extraRoots->isEmpty() ? $roots : $roots->concat($extraRoots), $user, withSidebarExtras: $withSidebarExtras);
        $rows = array_slice($builtRows, 0, $roots->count());
        $rows = $filter === ThreadListFilter::Review ? $rows : self::withFailuresGrouped($rows);
        $summaries = $filter === ThreadListFilter::Review ? self::reviewSummaries($roots, $user) : [];

        $needsYouCount = count(array_filter($rows, fn (array $row): bool => $row['needsYouReason'] !== null));
        // The badge counts the viewer's whole Mine set, whatever tab, search or filter is showing.
        $attentionCount = match (true) {
            ! $isOtherTab => self::attentionCountOf($rows),
            $mineRoots !== null => self::attentionCountOf(self::withFailuresGrouped(self::mineRowsOf($builtRows, $roots->concat($extraRoots), $mineRoots))),
            default => self::attentionCountOf(self::withFailuresGrouped(self::rows(self::mineRoots($user), $user))),
        };
        $facets = self::withPickedKeys(self::facets($rows, $user), $sources, $starters, $repos);

        // ponytail: filters the whole tab in memory; move to whereSources / whereStarters / whereRepos in SQL once the list paginates.
        $rows = array_filter($rows, fn (array $row): bool => ($sources === [] || in_array($row['source']['key'], $sources, true))
            && ($starters === [] || in_array($row['starter']['key'], $starters, true))
            && ($repos === [] || array_intersect(array_keys($row['repoWork']), $repos) !== []));
        $rows = array_map(self::withoutRepoWork(...), $rows);

        $reviewCountFromSummaries = count(array_filter($summaries, fn (array $summary): bool => in_array($summary['state'], [ReviewState::BackToYou->value, ReviewState::NotReviewed->value], true)));
        $starred = [];
        $needsYou = [];
        $rest = [];
        $review = null;

        if ($filter === ThreadListFilter::Review) {
            $review = ['needsGitHubLink' => $user->github_login === null, 'backToYou' => [], 'notReviewed' => [], 'withYak' => [], 'approved' => []];
            $keys = [ReviewState::BackToYou->value => 'backToYou', ReviewState::NotReviewed->value => 'notReviewed', ReviewState::WithYak->value => 'withYak', ReviewState::Approved->value => 'approved'];

            foreach ($rows as $index => $row) {
                if (isset($summaries[$index])) {
                    $review[$keys[$summaries[$index]['state']]][] = [...$row, 'review' => $summaries[$index]];
                }
            }

            $rows = [];
        }

        foreach ($rows as $row) {
            if ($row['isStarred']) {
                $starred[] = $row;
            } elseif ($row['needsYouReason'] === null) {
                $rest[] = $row;
            } else {
                $needsYou[] = $row;
            }
        }

        $response = [
            'starred' => $starred,
            'needsYou' => $needsYou,
            'threads' => $rest,
            'needsYouCount' => $needsYouCount,
            'reviewCount' => match (true) {
                ! $withReviewCount => 0,
                $filter === ThreadListFilter::Review && $searchText === '' => $reviewCountFromSummaries,
                default => self::reviewCountFor($user),
            },
            'hasAnyThreads' => $roots->isNotEmpty() || self::hasAnyThreads($user),
            'facets' => $facets,
            'attentionCount' => $attentionCount,
            'grouping' => $user->thread_list_grouping === 'date' ? 'date' : 'state',
            // Merged starts folded until the person chooses otherwise.
            'collapsedGroups' => $user->thread_list_collapsed === null ? ['state:merged'] : array_values(array_filter($user->thread_list_collapsed, is_string(...))),
        ];

        if ($withSidebarExtras && $filter === ThreadListFilter::Mine && $searchText === '') {
            $response['merged'] = array_map(self::withoutRepoWork(...), self::rows(self::recentlyMergedRoots($user), $user));
            $response['unthreadedPullRequests'] = self::unthreadedPullRequests($user);
        }

        if ($review !== null) {
            $response['review'] = $review;
        }

        return $response;
    }

    /**
     * The viewer's open Mine roots, review requests included.
     *
     * @return Collection<int, Thread>
     */
    private static function mineRoots(User $user): Collection
    {
        return self::rootsQuery($user, 'open')->where(fn (Builder $query) => self::mine($query, $user)->orWhere(fn (Builder $query) => self::asksForReviewFrom($query, $user)))->get();
    }

    /**
     * @param  list<array<string, mixed>>  $builtRows  one row per root in `$builtRoots`
     * @param  Collection<int, Thread>  $builtRoots
     * @param  Collection<int, Thread>  $mineRoots
     * @return list<array<string, mixed>>
     */
    private static function mineRowsOf(array $builtRows, Collection $builtRoots, Collection $mineRoots): array
    {
        $mineIds = array_flip($mineRoots->pluck('id')->all());
        $builtIds = $builtRoots->pluck('id')->values()->all();

        return array_values(array_filter($builtRows, fn (int $index): bool => isset($mineIds[$builtIds[$index]]), ARRAY_FILTER_USE_KEY));
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private static function attentionCountOf(array $rows): int
    {
        return count(array_filter($rows, fn (array $row): bool => ThreadState::from($row['viewerState'])->countsTowardBadge()));
    }

    /**
     * The viewer's open root threads with the relations a row needs.
     *
     * @return Builder<Thread>
     */
    private static function rootsQuery(User $user, ?string $status, bool $withReviewData = false): Builder
    {
        return Thread::query()
            ->withoutVisibilityScope()
            ->visibleTo($user)
            ->listed()
            ->whereNull('parent_thread_id')
            ->when($status !== null, fn (Builder $query) => $query->where('status', $status))
            ->select('threads.*')
            ->addSelect(['latest_run_id' => self::latestRunId()])
            ->withExists('shares as is_shared')
            ->when($withReviewData, fn (Builder $query) => $query->addSelect(['latest_turn_state' => self::latestTurnState()]))
            ->with([
                'creator:id,name,avatar_url',
                'children.creator:id,name,avatar_url',
                'tasks' => fn ($query) => $query->select(['id', 'thread_id', 'status', 'started_by_user_id', 'completed_at', DB::raw('SUBSTR(error_log, 1, 300) AS error_log')])->orderBy('id'),
                'children' => function (Relation $relation) use ($user, $status, $withReviewData): void {
                    self::scopeChildren($relation, $user, $status);

                    if ($withReviewData) {
                        $relation->getQuery()->addSelect(['latest_turn_state' => self::latestTurnState()]);
                    }
                },
                'children.tasks' => fn ($query) => $query->select(['id', 'thread_id', 'status', 'started_by_user_id', 'completed_at', DB::raw('SUBSTR(error_log, 1, 300) AS error_log')])->orderBy('id'),
                'repositories:' . ($withReviewData ? self::REVIEW_COLUMNS : self::ROW_COLUMNS),
                'children.repositories:' . ($withReviewData ? self::REVIEW_COLUMNS : self::ROW_COLUMNS),
            ]);
    }

    /**
     * @param  Builder<Thread>  $query
     */
    private static function withOpenPullRequest(Builder $query): void
    {
        $isOpen = fn (Builder $repositories) => $repositories->where('pull_request_state', 'open');

        $query->whereHas('repositories', $isOpen)
            ->orWhereHas('children', fn (Builder $children) => $children->whereHas('repositories', $isOpen));
    }

    /**
     * The review summary of each row, by the row's position; rows without an open PR have none.
     * A viewer without a GitHub login has none either, as no review can match them.
     *
     * @param  Collection<int, Thread>  $roots
     * @return array<int, array<string, mixed>>
     */
    private static function reviewSummaries(Collection $roots, User $user): array
    {
        if ($user->github_login === null) {
            return [];
        }

        $drivenAt = self::latestDrivenRunStarts($roots, $user);
        $summaries = [];

        foreach ($roots as $index => $root) {
            $threadIds = $root->children->pluck('id')->prepend($root->id);
            $latest = $threadIds->map(fn (int $id): mixed => $drivenAt->get($id))->filter()->max();
            $isRunning = self::isWithYak($root);
            $summary = ReviewQueue::summarize($root, $user, $isRunning, $latest === null ? null : Carbon::parse($latest));

            if ($summary !== null) {
                $summaries[$index] = $summary;
            }
        }

        return $summaries;
    }

    /**
     * When the viewer last started a turn on each root or sub-thread, by thread id.
     *
     * @param  Collection<int, Thread>  $roots
     * @return Collection<int, mixed>
     */
    private static function latestDrivenRunStarts(Collection $roots, User $user): Collection
    {
        return TaskRun::query()
            ->where('driver_user_id', $user->id)
            ->whereIn('thread_id', $roots->pluck('id')->concat($roots->flatMap(fn (Thread $root) => $root->children->pluck('id')))->all())
            ->groupBy('thread_id')
            ->selectRaw('thread_id, max(started_at) as latest_started_at')
            ->pluck('latest_started_at', 'thread_id');
    }

    /**
     * Back to you plus Not reviewed for the viewer's Mine threads. It ignores search and the source and
     * starter filters, and builds no rows: a few narrow queries over the threads that have an open PR.
     */
    private static function reviewCountFor(User $user): int
    {
        if ($user->github_login === null) {
            return 0;
        }

        $roots = Thread::query()
            ->withoutVisibilityScope()
            ->visibleTo($user)
            ->listed()
            ->whereNull('parent_thread_id')
            ->where(fn (Builder $query) => self::mine($query, $user))
            ->where(fn (Builder $query) => self::withOpenPullRequest($query))
            ->select('threads.*')
            ->addSelect(['latest_turn_state' => self::latestTurnState()])
            ->with([
                'children' => function (Relation $relation) use ($user): void {
                    self::scopeChildren($relation, $user, null);
                    $relation->getQuery()->addSelect(['latest_turn_state' => self::latestTurnState()]);
                },
                'repositories:' . self::REVIEW_COLUMNS,
                'children.repositories:' . self::REVIEW_COLUMNS,
            ])
            ->get();

        if ($roots->isEmpty()) {
            return 0;
        }

        $all = $roots->concat($roots->flatMap(fn (Thread $root) => $root->children));
        $withAgents = ! ThreadAgent::isEnabled() ? collect() : ThreadAgent::query()->running()->whereIn('thread_id', $all->pluck('id')->all())->distinct()->pluck('thread_id')->flip();
        $all->each(fn (Thread $thread) => $thread->setAttribute('has_running_agents', $withAgents->has($thread->id)));
        ThreadRepository::loadChecksSettings($all->flatMap(fn (Thread $thread) => $thread->repositories));
        $drivenAt = self::latestDrivenRunStarts($roots, $user);
        $count = 0;

        foreach ($roots as $root) {
            $isRunning = self::isWithYak($root);
            $latest = $root->children->pluck('id')->prepend($root->id)->map(fn (int $id): mixed => $drivenAt->get($id))->filter()->max();
            $state = ReviewQueue::summarize($root, $user, $isRunning, $latest === null ? null : Carbon::parse($latest))['state'] ?? null;
            $count += in_array($state, [ReviewState::BackToYou->value, ReviewState::NotReviewed->value], true) ? 1 : 0;
        }

        return $count;
    }

    /**
     * Whether the thread or a sub-thread has a turn running or queued, or an agent still working. Needs
     * `latest_turn_state` and `has_running_agents` on the loaded threads.
     */
    private static function isWithYak(Thread $root): bool
    {
        $activeStates = array_column(ThreadTurns::ACTIVE_STATES, 'value');

        return collect([$root])->concat($root->children)->contains(fn (Thread $thread): bool => in_array($thread->getAttribute('latest_turn_state'), $activeStates, true)
            || $thread->getAttribute('has_running_agents') === true);
    }

    /**
     * The latest runs of the threads, keyed by run id, and marks the threads that still have an agent working.
     * Two queries however many threads. Each thread needs the `latest_run_id` column `latestRunId()` selects.
     *
     * @param  Collection<int, Thread>  $threads
     * @return Collection<int, TaskRun>
     */
    private static function runsFor(Collection $threads): Collection
    {
        $runs = TaskRun::query()
            ->whereIn('id', $threads->map(fn (Thread $thread): mixed => $thread->getAttribute('latest_run_id'))->filter()->all())
            ->get(['id', 'thread_id', 'turn_state', 'finished_at', 'updated_at', 'last_result_event->is_error as is_error_result', 'last_result_event->walkthrough_checks_failed as checks_failed_result'])
            // Of the result only whether it is an error: the rest holds the whole reply.
            ->each(fn (TaskRun $run) => $run->setAttribute('last_result_event', ['is_error' => in_array((string) $run->getAttribute('is_error_result'), ['true', '1'], true), 'walkthrough_checks_failed' => in_array((string) $run->getAttribute('checks_failed_result'), ['true', '1'], true)]))
            ->keyBy('id');
        // Agents run on after Claude's reply: a thread with one still working shows as running.
        $withAgents = ! ThreadAgent::isEnabled() ? collect() : ThreadAgent::query()->running()->whereIn('thread_id', $threads->pluck('id')->all())->distinct()->pluck('thread_id')->flip();
        $threads->each(fn (Thread $thread) => $thread->setAttribute('has_running_agents', $withAgents->has($thread->id)));
        $recordingRunIds = ThreadTurnMessage::query()->whereIn('task_run_id', $runs->keys()->all())->where('kind', TurnMessageKind::Prompt)->whereIn('intent', WalkthroughTurn::INTENTS)->pluck('task_run_id')->flip();
        $threads->each(fn (Thread $thread) => $thread->setAttribute('is_recording_walkthrough', $recordingRunIds->has($thread->getAttribute('latest_run_id'))));

        return $runs;
    }

    /**
     * The list status value of each thread, keyed by thread id, as the thread's list row shows it.
     *
     * @param  Collection<int, Thread>  $threads  each with the `latest_run_id` column
     * @return array<int, string>
     */
    public static function statusesFor(Collection $threads): array
    {
        if ($threads->isEmpty()) {
            return [];
        }

        $runs = self::runsFor($threads);
        $statuses = [];

        foreach ($threads as $thread) {
            $statuses[$thread->id] = self::status($thread, $runs->get($thread->getAttribute('latest_run_id')))->value;
        }

        return $statuses;
    }

    /**
     * The rows of the given roots, each with its visible sub-thread rows.
     *
     * @param  Collection<int, Thread>  $roots
     * @param  bool  $withSidebarExtras  whether each open pull request also carries the glyph of its review, and each open root its `startedAt`
     * @return list<array<string, mixed>>
     */
    private static function rows(Collection $roots, User $user, bool $withSidebarExtras = false): array
    {
        if ($roots->isEmpty()) {
            return [];
        }

        $all = $roots->concat($roots->flatMap(fn (Thread $root) => $root->children));
        $runs = self::runsFor($all);
        $seen = ThreadView::query()
            ->where('user_id', $user->id)
            ->whereIn('thread_id', $all->pluck('id')->all())
            ->pluck('last_seen_at', 'thread_id');

        $starredIds = ThreadStar::query()
            ->where('user_id', $user->id)
            ->whereIn('thread_id', $roots->pluck('id')->all())
            ->pluck('thread_id')
            ->all();

        $startOfDay = now()->startOfDay();
        $startOfWeek = now()->startOfWeek();
        $waits = ThreadWaits::for($all, $user);
        ThreadRepository::loadChecksSettings($all->flatMap(fn (Thread $thread) => $thread->repositories));
        $accessRequests = self::accessRequestLabels($roots, $user);
        $subThreads = SubThreadState::for($all->filter(fn (Thread $thread): bool => $thread->isChild())->values(), $user, $waits);
        $reviewKinds = self::reviewKinds($all->filter(fn (Thread $thread): bool => $thread->isChild())->pluck('id'));
        $researchParentIds = $roots->filter(fn (Thread $root): bool => $root->isResearchChild())->pluck('parent_thread_id')->all();
        $researchParentFlags = $researchParentIds === [] ? collect() : Thread::query()->withoutGlobalScopes()->whereIn('id', $researchParentIds)->pluck('has_public_repo_limits', 'id');
        $ownedIds = $all->isEmpty() ? [] : array_flip(Thread::query()->withoutGlobalScopes()->whereIn('id', $all->pluck('id')->all())->where(fn (Builder $query) => self::mine($query, $user))->pluck('id')->all());
        $openReviews = self::openReviews($all);
        $reviewWork = self::reviewWork($all, $runs, $openReviews);
        $now = now();
        $rows = [];

        foreach ($roots as $root) {
            $isPrivate = $root->visibility === ThreadVisibility::Private;
            $isShared = $isPrivate && (bool) $root->getAttribute('is_shared');
            // Everyone who can see a thread drives it and its sub-threads.
            $children = array_values($root->children->map(fn (Thread $child): array => [
                ...self::row($child, $runs, $seen, $user, $startOfDay, $startOfWeek, $isPrivate, $isShared, [], false, false, $waits[$child->id]),
                'isPublic' => $child->isResearchChild() ? (bool) $root->has_public_repo_limits : (bool) $child->has_public_repo_limits,
                ...self::subThreadKeys($child, $subThreads[$child->id]),
                ...(isset($reviewKinds[$child->id]) ? ['reviewKind' => $reviewKinds[$child->id]] : []),
                'canClose' => $child->isOpen(),
            ])->all());
            $children = array_values($root->children->values()->map(fn (Thread $child, int $index): array => self::withViewerState($children[$index], $child, $user, isset($ownedIds[$child->id]), $waits, $reviewWork, [], $now))->all());
            $row = self::row($root, $runs, $seen, $user, $startOfDay, $startOfWeek, $isPrivate, $isShared, $children, in_array($root->id, $starredIds, true), true, $waits[$root->id]);

            if ($root->isChild()) {
                $row = [...$row, ...self::subThreadKeys($root, $subThreads[$root->id]), ...(isset($reviewKinds[$root->id]) ? ['reviewKind' => $reviewKinds[$root->id]] : []), 'isPublic' => $root->isResearchChild() ? (bool) $researchParentFlags->get($root->parent_thread_id) : (bool) $root->has_public_repo_limits];
            }

            if ($row['needsYouReason'] === null && $root->isOpen() && isset($accessRequests[$root->id])) {
                $row['needsYouReason'] = NeedsYouReason::AccessRequest->value;
                $row['needsYouLabel'] = $accessRequests[$root->id];
            }

            $needyChildren = array_values(array_filter($children, fn (array $child): bool => $child['needsYouReason'] !== null));

            if ($row['needsYouReason'] === null && $needyChildren !== []) {
                $count = count($needyChildren);
                $reviewKindsOfNeedy = [];

                foreach ($needyChildren as $child) {
                    $kind = $child['needsYouReason'] === NeedsYouReason::PublicText->value ? ($child['reviewKind'] ?? null) : null;

                    if ($kind === 'brief' || $kind === 'message') {
                        $reviewKindsOfNeedy[] = $kind;
                    }
                }

                $row['needsYouReason'] = $needyChildren[0]['needsYouReason'];
                $row['needsYouLabel'] = match (true) {
                    count($reviewKindsOfNeedy) === $count => self::reviewSentence($reviewKindsOfNeedy),
                    $count > 1 => $count . ' sub-threads need you',
                    $needyChildren[0]['needsYouReason'] === NeedsYouReason::Question->value => $needyChildren[0]['name'] . ' asks you',
                    $needyChildren[0]['needsYouLabel'] === SubThreadState::COULD_NOT_START => SubThreadState::COULD_NOT_START . ': ' . $needyChildren[0]['name'],
                    default => $needyChildren[0]['name'] . ': ' . ($needyChildren[0]['state'] === 'needs_you' ? $needyChildren[0]['stateText'] : $needyChildren[0]['needsYouLabel']),
                };
            }

            $row['isUnread'] = $row['isUnread'] || in_array(true, array_column($children, 'isUnread'), true);
            $row = self::withViewerState($row, $root, $user, isset($ownedIds[$root->id]), $waits, $reviewWork, array_map(fn (array $child): ThreadState => ThreadState::from($child['viewerState']), $children), $now);

            if ($withSidebarExtras && $root->isOpen()) {
                $row['startedAt'] = $root->created_at?->toIso8601String();
            }

            $rows[] = $row;
        }

        return $withSidebarExtras ? self::withReviewGlyphs($rows, $openReviews) : $rows;
    }

    /**
     * The review of each open pull request the threads hold, by its URL, read for all of them at once from the database.
     *
     * @param  Collection<int, Thread>  $threads
     * @return array<string, array{row: ThreadRepository, review: ReviewRow}>
     */
    private static function openReviews(Collection $threads): array
    {
        $urls = $threads->flatMap(fn (Thread $thread) => $thread->repositories)
            ->filter(fn (ThreadRepository $repository): bool => $repository->pull_request_url !== null && in_array(PullRequestLinkData::fromRow($repository)['state'], ['open', 'draft'], true))
            ->pluck('pull_request_url')->unique();

        if ($urls->isEmpty()) {
            return [];
        }

        $held = ThreadRepository::query()
            ->whereIn('pull_request_url', $urls->all())
            ->where('role', '!=', RepositoryRole::Context->value)
            ->orderBy('id')
            ->get()
            ->unique('pull_request_url');
        $reviews = [];

        foreach (app(ThreadReviews::class)->forPullRequestRows($held) as $review) {
            $reviews[$review['pullRequest']['url']] = $review;
        }

        $open = [];

        foreach ($held as $row) {
            $open[(string) $row->pull_request_url] = ['row' => $row, 'review' => $reviews[(string) $row->pull_request_url]];
        }

        return $open;
    }

    /**
     * What Yak still does for the review of each open pull request, by id of its row: the same answer as the thread's
     * header. {@see ReviewStatusData} reads one pull request at a time, so it is asked only about those where something
     * is left to do and that a running turn or review does not already hold back.
     *
     * @param  Collection<int, Thread>  $threads
     * @param  Collection<int, TaskRun>  $runs
     * @param  array<string, array{row: ThreadRepository, review: ReviewRow}>  $openReviews
     * @return array<int, 'fixing'|'reviewing'>
     */
    private static function reviewWork(Collection $threads, Collection $runs, array $openReviews): array
    {
        $repositories = $threads
            // A main thread that works says so itself; a sub-thread's work must also reach the row of its main thread.
            ->filter(fn (Thread $thread): bool => $thread->isOpen() && ($thread->isChild() || self::status($thread, $runs->get($thread->getAttribute('latest_run_id'))) !== ThreadListStatus::Running))
            ->flatMap(fn (Thread $thread) => $thread->repositories);
        $work = array_map(fn (): string => 'reviewing', self::yakReviewingRows($repositories));
        $statuses = [];

        foreach ($repositories as $repository) {
            $url = (string) $repository->pull_request_url;
            $open = $openReviews[$url] ?? null;

            if (isset($work[$repository->id]) || $open === null || ! self::hasReviewWorkLeft($open['row'], $open['review'])) {
                continue;
            }

            $status = $statuses[$url] ??= ReviewStatusData::for($open['row'], $open['review']);

            if ($status['tone'] === 'work') {
                $work[$repository->id] = $status['key'] === 'fixing' ? 'fixing' : 'reviewing';
            }
        }

        return $work;
    }

    /**
     * Whether the review loop can have a next step on the pull request, told from what the list holds already.
     *
     * @param  ReviewRow  $review
     */
    private static function hasReviewWorkLeft(ThreadRepository $row, array $review): bool
    {
        if ($row->review_stopped_for !== null || ReviewLoop::isHeldBacklog($row)) {
            return false;
        }

        return $row->review_fix_run_id !== null
            || $review['isBehindHead']
            || $review['findings']['open'] > 0
            || in_array($review['state'], ['queued', 'reviewing', 'deep_running', 'deep_held'], true)
            || array_any($review['teammates'], fn (array $teammate): bool => $teammate['openThreads'] > 0 || in_array($teammate['state'], ['changes_requested', 'commented'], true));
    }

    /**
     * Gives each open pull request of the rows its review glyph.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, array{row: ThreadRepository, review: ReviewRow}>  $openReviews
     * @return list<array<string, mixed>>
     */
    private static function withReviewGlyphs(array $rows, array $openReviews): array
    {
        if ($openReviews === []) {
            return $rows;
        }

        $glyphs = array_map(fn (array $open): ?array => ThreadReviewsData::glyph($open['review']), $openReviews);

        $withGlyphs = fn (array $listed): array => [
            ...$listed,
            'pullRequests' => array_map(fn (array $pullRequest): array => [...$pullRequest, 'review' => $glyphs[$pullRequest['url']] ?? null], $listed['pullRequests']),
        ];

        return array_map(fn (array $row): array => [...$withGlyphs($row), 'children' => array_map($withGlyphs, $row['children'])], $rows);
    }

    /**
     * One thread's row, in the shape the list uses; null when the viewer may not see it.
     *
     * @return array<string, mixed>|null
     */
    public static function rowFor(User $user, Thread $thread): ?array
    {
        $roots = Thread::query()
            ->withoutVisibilityScope()
            ->visibleTo($user)
            ->whereKey($thread->id)
            ->select('threads.*')
            ->addSelect(['latest_run_id' => self::latestRunId()])
            ->withExists('shares as is_shared')
            ->with([
                'creator:id,name,avatar_url',
                'children.creator:id,name,avatar_url',
                'tasks' => fn ($query) => $query->select(['id', 'thread_id', 'status', 'started_by_user_id', 'completed_at'])->orderBy('id'),
                'children' => fn (Relation $relation) => self::scopeChildren($relation, $user, $thread->status->value),
                'children.tasks' => fn ($query) => $query->select(['id', 'thread_id', 'status', 'started_by_user_id', 'completed_at'])->orderBy('id'),
                'repositories:' . self::ROW_COLUMNS,
                'children.repositories:' . self::ROW_COLUMNS,
            ])
            ->get();

        $row = self::rows($roots, $user)[0] ?? null;

        // A sub-thread's row is built as the list builds it: the root's privacy, and no delete from the list.
        if ($row !== null && $thread->parent_thread_id !== null) {
            $row['isPrivate'] = $thread->isPrivate();
            $row['isShared'] = $row['isPrivate'] && $thread->rootThread()->shares()->exists();
            $row['canDelete'] = false;
            $row['canClose'] = $thread->isOpen() && app(ThreadAccess::class)->canDrive($user, $thread);
        }

        return $row === null ? null : self::withoutRepoWork($row);
    }

    /**
     * What a person has to read for each sub-thread before its text is sent: its brief first, else a message.
     *
     * @param  Collection<int, int>  $childIds
     * @return array<int, 'brief'|'message'>
     */
    private static function reviewKinds(Collection $childIds): array
    {
        if ($childIds->isEmpty()) {
            return [];
        }

        $kinds = [];

        foreach (PublicTextCheck::query()->whereIn('to_thread_id', $childIds)->where('state', PublicTextCheckState::Waiting)->get(['to_thread_id', 'kind']) as $check) {
            $kinds[$check->to_thread_id] = ($kinds[$check->to_thread_id] ?? null) === 'brief' || $check->kind === PublicTextCheckKind::Brief ? 'brief' : 'message';
        }

        return $kinds;
    }

    /**
     * What the main row says when its sub-threads wait for a person to read their text: "1 brief to review".
     *
     * @param  list<'brief'|'message'>  $kinds
     */
    private static function reviewSentence(array $kinds): string
    {
        $count = count($kinds);
        $briefs = count(array_filter($kinds, fn (string $kind): bool => $kind === 'brief'));
        $noun = match (true) {
            $briefs === $count => 'brief',
            $briefs === 0 => 'message',
            default => 'text',
        };

        return "{$count} {$noun}" . ($count === 1 ? '' : 's') . ' to review';
    }

    /**
     * What only the row of a sub-thread says: its short name and its state in the words of the plan board.
     *
     * @param  SubThread  $subThread
     * @return array{name: string, stackState: string, state: string, stateText: string, takenOver: bool, needsYouReason?: null, needsYouLabel?: null}
     */
    private static function subThreadKeys(Thread $child, array $subThread): array
    {
        $keys = [
            'name' => $child->shortName(),
            'stackState' => $subThread['stackState'],
            'state' => $subThread['state'],
            'stateText' => $subThread['text'],
            'takenOver' => $child->taken_over_at !== null,
        ];

        return in_array($subThread['state'], SubThreadState::OVER_STATES, true) ? [...$keys, 'needsYouReason' => null, 'needsYouLabel' => null] : $keys;
    }

    /**
     * Counts the tab's root rows by source, by starter and by repository for the filter menu. A repository also
     * counts the rows that are working now, so the menu can mark it.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{sources: list<array{key: string, label: string, count: int}>, starters: list<array{key: string, name: string, avatarUrl: ?string, count: int}>, repos: list<array{key: string, count: int, workingCount: int}>}
     */
    private static function facets(array $rows, User $viewer): array
    {
        $sources = [];
        $starters = [];
        $repos = [];

        foreach ($rows as $row) {
            $source = $row['source'];
            $starter = $row['starter'];
            $sources[$source['key']] ??= ['key' => $source['key'], 'label' => $source['label'], 'count' => 0];
            $sources[$source['key']]['count']++;
            $starters[$starter['key']] ??= ['key' => $starter['key'], 'name' => $starter['name'], 'avatarUrl' => $starter['avatarUrl'], 'count' => 0];
            $starters[$starter['key']]['count']++;

            foreach ($row['repoWork'] as $repo => $isWorking) {
                $repos[$repo] ??= ['key' => $repo, 'count' => 0, 'workingCount' => 0];
                $repos[$repo]['count']++;
                $repos[$repo]['workingCount'] += $isWorking ? 1 : 0;
            }
        }

        $viewerKey = 'user:' . $viewer->id;
        $sourceList = array_values($sources);
        $starterList = array_values($starters);
        $repoList = array_values($repos);
        usort($repoList, fn (array $a, array $b): int => [$b['count'], $a['key']] <=> [$a['count'], $b['key']]);
        usort($sourceList, fn (array $a, array $b): int => [$b['count'], $a['label']] <=> [$a['count'], $b['label']]);
        usort($starterList, fn (array $a, array $b): int => [$a['key'] === 'yak', $a['key'] !== $viewerKey, $b['count'], $a['name']]
            <=> [$b['key'] === 'yak', $b['key'] !== $viewerKey, $a['count'], $b['name']]);

        return ['sources' => $sourceList, 'starters' => $starterList, 'repos' => $repoList];
    }

    /**
     * The repositories a thread works in (its own, those it changes, and those of its sub-threads; never a context
     * repository or the workspace and unknown placeholders), each with whether a thread working in it is running.
     * Only the list's facets and repository filter read it: it leaves the row before the list is sent.
     *
     * @param  list<array<string, mixed>>  $children
     * @return array<string, bool>
     */
    private static function repoWork(Thread $thread, string $status, array $children): array
    {
        $isRunning = $status === ThreadListStatus::Running->value;
        $repos = [$thread->repo, ...$thread->repositories->filter(fn (ThreadRepository $row): bool => $row->role !== RepositoryRole::Context)->pluck('repo')->all()];
        $work = [];

        foreach ($repos as $repo) {
            if (is_string($repo) && ! in_array($repo, ['', Repository::WORKSPACE_SLUG, Thread::UNKNOWN_REPOSITORY], true)) {
                $work[$repo] = $isRunning;
            }
        }

        foreach ($children as $child) {
            $work = self::mergedRepoWork($work, $child['repoWork'] ?? []);
        }

        return $work;
    }

    /**
     * @param  array<string, bool>  $work
     * @param  array<string, bool>  $other
     * @return array<string, bool>
     */
    private static function mergedRepoWork(array $work, array $other): array
    {
        foreach ($other as $repo => $isWorking) {
            $work[$repo] = ($work[$repo] ?? false) || $isWorking;
        }

        return $work;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function withoutRepoWork(array $row): array
    {
        unset($row['repoWork']);

        if (isset($row['children']) && is_array($row['children'])) {
            $row['children'] = array_map(self::withoutRepoWork(...), $row['children']);
        }

        return $row;
    }

    /**
     * Appends each picked source, starter and repository the tab has no rows for, with count 0, so the menu and chips can name it.
     *
     * @param  array{sources: list<array{key: string, label: string, count: int}>, starters: list<array{key: string, name: string, avatarUrl: ?string, count: int}>, repos: list<array{key: string, count: int, workingCount: int}>}  $facets
     * @param  list<string>  $sources
     * @param  list<string>  $starters
     * @param  list<string>  $repos
     * @return array{sources: list<array{key: string, label: string, count: int}>, starters: list<array{key: string, name: string, avatarUrl: ?string, count: int}>, repos: list<array{key: string, count: int, workingCount: int}>}
     */
    private static function withPickedKeys(array $facets, array $sources, array $starters, array $repos): array
    {
        foreach (array_unique(array_diff($repos, array_column($facets['repos'], 'key'))) as $key) {
            $facets['repos'][] = ['key' => $key, 'count' => 0, 'workingCount' => 0];
        }

        foreach (array_diff($sources, array_column($facets['sources'], 'key')) as $key) {
            $source = ThreadSource::tryFrom($key);

            if ($source !== null) {
                $facets['sources'][] = ['key' => $key, 'label' => $source->label(), 'count' => 0];
            }
        }

        $missing = array_unique(array_diff($starters, array_column($facets['starters'], 'key')));
        $userIds = [];

        foreach ($missing as $key) {
            if (preg_match('/^user:(\d+)$/', $key, $matches) === 1) {
                $userIds[] = (int) $matches[1];
            }
        }

        $users = $userIds === [] ? collect() : User::query()->whereIn('id', $userIds)->get(['id', 'name', 'avatar_url'])->keyBy('id');

        foreach ($missing as $key) {
            $starter = match (true) {
                $key === 'yak' => ['name' => 'Yak', 'avatarUrl' => null],
                str_starts_with($key, 'name:') && strlen($key) > 5 => ['name' => substr($key, 5), 'avatarUrl' => null],
                preg_match('/^user:(\d+)$/', $key, $matches) === 1 && $users->has((int) $matches[1]) => [
                    'name' => $users->get((int) $matches[1])->name,
                    'avatarUrl' => is_string($avatarUrl = $users->get((int) $matches[1])->getAttribute('avatar_url')) ? $avatarUrl : null,
                ],
                default => null,
            };

            if ($starter !== null) {
                $facets['starters'][] = ['key' => $key, ...$starter, 'count' => 0];
            }
        }

        return $facets;
    }

    /**
     * Keeps a root whose title, or the title of a sub-thread the viewer may see, contains the search. A search that
     * is a pull request number, such as `695` or `#695`, also keeps the threads with a pull request of that number.
     *
     * @param  Builder<Thread>  $query
     */
    private static function matching(Builder $query, User $user, ?string $status, string $search): void
    {
        $pattern = self::likePattern($search);
        $like = 'lower(threads.title) like ? escape \'' . self::LIKE_ESCAPE . '\'';
        $number = preg_match('/^#?(\d{1,9})$/', $search, $matches) === 1 ? (int) $matches[1] : null;
        $numberedThreads = ThreadRepository::query()
            ->where('pull_request_number', $number)
            ->where('role', '!=', RepositoryRole::Context->value)
            ->select('thread_id');

        $query->where(function (Builder $query) use ($user, $status, $pattern, $like, $number, $numberedThreads): void {
            $query->whereRaw($like, [$pattern])
                ->when($number !== null, fn (Builder $roots) => $roots->orWhereIn('threads.id', $numberedThreads))
                ->orWhereIn('threads.id', app(ThreadAccess::class)
                    ->scopeVisibleTo(Thread::query()->withoutGlobalScope(VisibleThreadScope::class), $user)
                    ->whereNotNull('threads.parent_thread_id')
                    ->when($status !== null, fn (Builder $children) => $children->where('threads.status', $status))
                    ->where(fn (Builder $children) => $children->whereRaw($like, [$pattern])->when($number !== null, fn (Builder $numbered) => $numbered->orWhereIn('threads.id', $numberedThreads)))
                    ->select('threads.parent_thread_id'));
        });
    }

    private static function hasAnyThreads(User $user): bool
    {
        return Thread::query()
            ->withoutVisibilityScope()
            ->visibleTo($user)
            ->listed()
            ->whereNull('parent_thread_id')
            ->exists();
    }

    /**
     * Leaves out the threads whose close is queued and still alive: the person who closed one is done with it, so it
     * leaves the open list at once while its sandbox stops in the background. It comes back when the close fails or
     * goes stale.
     *
     * @param  Builder<Thread>  $query
     * @return Builder<Thread>
     */
    private static function withoutClosing(Builder $query): Builder
    {
        $kind = 'thread.close';
        $aliveSince = now()->subSeconds(ActionRun::staleAfterSeconds($kind));

        return $query->whereNotExists(fn (QueryBuilder $runs) => $runs->selectRaw('1')
            ->from('action_runs')
            ->where('action_runs.subject_type', (new Thread)->getMorphClass())
            ->whereColumn('action_runs.subject_id', 'threads.id')
            ->where('action_runs.kind', $kind)
            ->where('action_runs.status', 'pending')
            ->where(DB::raw('COALESCE(action_runs.heartbeat_at, action_runs.created_at)'), '>=', $aliveSince));
    }

    /**
     * @param  Relation<Thread, Thread, mixed>  $relation
     */
    private static function scopeChildren(Relation $relation, User $user, ?string $status): void
    {
        $children = $relation->getQuery()->withoutGlobalScope(VisibleThreadScope::class);

        app(ThreadAccess::class)->scopeVisibleTo($children, $user)
            ->when($status !== null, fn (Builder $query) => $query->where('status', $status))
            ->select('threads.*')
            ->addSelect([
                'latest_run_id' => self::latestRunId(),
                'plan_part_name' => ThreadPlanPart::query()->select('name')->whereColumn('child_thread_id', 'threads.id')->limit(1),
            ])
            ->orderBy('id');
    }

    /**
     * @return Builder<TaskRun>
     */
    private static function latestTurnState(): Builder
    {
        return TaskRun::query()
            ->select('turn_state')
            ->whereColumn('task_runs.thread_id', 'threads.id')
            ->orderByDesc('id')
            ->limit(1);
    }

    /**
     * @return Builder<TaskRun>
     */
    public static function latestRunId(): Builder
    {
        return TaskRun::query()
            ->select('id')
            ->whereColumn('task_runs.thread_id', 'threads.id')
            ->orderByDesc('id')
            ->limit(1);
    }

    /**
     * Whether the Mine tab lists the thread for the viewer.
     */
    public static function isMine(User $user, Thread $thread): bool
    {
        return Thread::query()->withoutVisibilityScope()->whereKey($thread->id)->where(fn (Builder $query) => self::mine($query, $user)->orWhere(fn (Builder $query) => self::asksForReviewFrom($query, $user)))->exists();
    }

    /**
     * The people the Mine tab lists a root thread for: the same clauses as `mine`, read from the thread's side.
     *
     * @return list<int>
     */
    public static function ownerIds(Thread $root): array
    {
        $ids = collect([$root->created_by_user_id])
            ->merge(TaskRun::query()->where('thread_id', $root->id)->whereNotNull('driver_user_id')->pluck('driver_user_id'))
            ->merge(YakTask::query()->withoutGlobalScopes()->where('thread_id', $root->id)->whereNotNull('started_by_user_id')->pluck('started_by_user_id'))
            ->merge(Thread::query()->withoutGlobalScopes()->where('parent_thread_id', $root->id)->whereNotNull('brief_by_user_id')->pluck('brief_by_user_id'))
            ->merge(CoOwnerRequest::query()
                ->whereIn('task_id', YakTask::query()->withoutGlobalScopes()->where('thread_id', $root->id)->select('id'))
                ->where('status', CoOwnerRequestStatus::Pending)
                ->pluck('asked_user_ids')->flatten());

        if ($root->owner_user_id !== null && $root->visibility === ThreadVisibility::Private
            && ThreadAccessRequest::query()->where('thread_id', $root->id)->where('status', ThreadAccessRequestStatus::Pending)->exists()) {
            $ids->push($root->owner_user_id);
        }

        return array_values($ids->filter()->map(fn (mixed $id): int => (int) $id)->unique()->all());
    }

    /**
     * @param  Builder<Thread>  $query
     * @return Builder<Thread>
     */
    private static function mine(Builder $query, User $user): Builder
    {
        return $query->where(function (Builder $query) use ($user): void {
            $query->where('created_by_user_id', $user->id)
                ->orWhereHas('runs', fn (Builder $runs) => $runs->where('driver_user_id', $user->id))
                ->orWhereHas('tasks', fn (Builder $tasks) => $tasks->where('started_by_user_id', $user->id))
                // A sub-thread asks the person who wrote its brief anew, also in the thread of somebody else.
                ->orWhereHas('children', fn (Builder $children) => $children->withoutGlobalScopes()->where('brief_by_user_id', $user->id))
                ->orWhereHas('tasks', fn (Builder $tasks) => $tasks->whereIn('tasks.id', CoOwnerRequest::query()
                    ->select('task_id')
                    ->where('status', CoOwnerRequestStatus::Pending)
                    ->whereJsonContains('asked_user_ids', $user->id)))
                // The owner may not be the person who started the thread, and only the owner can answer a request.
                ->orWhere(fn (Builder $owned) => $owned->where('owner_user_id', $user->id)->where('visibility', ThreadVisibility::Private)
                    ->whereIn('threads.id', ThreadAccessRequest::query()->select('thread_id')->where('status', ThreadAccessRequestStatus::Pending)));
        });
    }

    /**
     * Threads whose pull request, or a sub-thread's, asks the viewer for a review.
     *
     * @param  Builder<Thread>  $query
     * @return Builder<Thread>
     */
    private static function asksForReviewFrom(Builder $query, User $user): Builder
    {
        if ($user->github_login === null) {
            return $query->whereRaw('1 = 0');
        }

        $login = strtolower($user->github_login);
        $isAsked = fn (Builder $repositories) => $repositories->where('pull_request_state', 'open')->whereJsonContains('pull_request_requested_reviewers', $login);

        return $query->whereHas('repositories', $isAsked)
            ->orWhereHas('children', fn (Builder $children) => $children->whereHas('repositories', $isAsked));
    }

    /**
     * The viewer's threads that closed because their pull requests merged, within the Merged window.
     *
     * @return Collection<int, Thread>
     */
    private static function recentlyMergedRoots(User $user): Collection
    {
        return self::rootsQuery($user, 'closed')
            ->where(fn (Builder $query) => self::mine($query, $user))
            ->where('close_reason', 'pr_merged')
            ->where('closed_at', '>=', now()->subHours(ThreadStateRule::MERGED_HOURS))
            ->orderByDesc('closed_at')
            ->get();
    }

    /**
     * The viewer's open pull requests that no thread works on, as the last queued read from GitHub left them.
     *
     * @return array{state: string, items: list<array{repo: string, number: int, title: string, url: string, isDraft: bool}>}
     */
    private static function unthreadedPullRequests(User $user): array
    {
        if ($user->github_login === null) {
            return ['state' => 'ready', 'items' => []];
        }

        $read = app(OpenWorkList::class)->readMine($user);
        $items = [];

        foreach ($read['data'] ?? [] as $pullRequest) {
            if ($pullRequest['thread'] === null) {
                $items[] = ['repo' => $pullRequest['repo'], 'number' => $pullRequest['number'], 'title' => $pullRequest['title'], 'url' => $pullRequest['url'], 'branch' => $pullRequest['branch'], 'isDraft' => $pullRequest['isDraft']];
            }
        }

        return ['state' => $read['state'], 'items' => $items];
    }

    /**
     * A contains pattern for `lower(column) like ? escape '!'`: the search is lowercased and `%`, `_` and `!` match literally.
     */
    public static function likePattern(string $search): string
    {
        $escape = self::LIKE_ESCAPE;

        return '%' . preg_replace('/[' . preg_quote($escape, '/') . '%_]/', $escape . '$0', Str::lower($search)) . '%';
    }

    /**
     * Who asks for access to the viewer's own threads, in one line per thread id.
     *
     * @param  Collection<int, Thread>  $roots
     * @return array<int, string>
     */
    private static function accessRequestLabels(Collection $roots, User $viewer): array
    {
        $ownIds = $roots->where('visibility', ThreadVisibility::Private)->where('owner_user_id', $viewer->id)->pluck('id')->all();

        if ($ownIds === []) {
            return [];
        }

        return ThreadAccessRequest::query()
            ->with('user')
            ->whereIn('thread_id', $ownIds)
            ->where('status', ThreadAccessRequestStatus::Pending)
            ->get()
            ->groupBy('thread_id')
            ->map(fn (Collection $requests): string => $requests->count() === 1
                ? $requests->first()?->user?->name . ' asks for access'
                : $requests->count() . ' people ask for access')
            ->all();
    }

    /**
     * @param  Collection<int, TaskRun>  $runs
     * @param  Collection<int, mixed>  $seen
     * @param  list<array<string, mixed>>  $children
     * @param  ?Wait  $wait
     * @return array<string, mixed>
     */
    private static function row(Thread $thread, Collection $runs, Collection $seen, User $viewer, CarbonInterface $startOfDay, CarbonInterface $startOfWeek, bool $isPrivate, bool $isShared, array $children, bool $isStarred, bool $canDelete, ?array $wait): array
    {
        $run = $runs->get($thread->getAttribute('latest_run_id'));
        [$reason, $label] = $thread->isOpen() ? self::needsYou($thread, $wait, $run, $viewer) : [null, null];
        $isUnread = $thread->isOpen() && self::isUnread($run, $seen->get($thread->id), $thread->created_by_user_id === $viewer->id);
        $status = self::status($thread, $run)->value;

        return [
            'id' => $thread->public_id,
            'title' => Str::limit($thread->title, 120),
            'repo' => self::repoLabel($thread),
            'step' => $thread->current_step,
            'status' => $status,
            'repoWork' => self::repoWork($thread, $status, $children),
            'isQueued' => $thread->isOpen() && self::isQueued($thread),
            'needsYouReason' => $reason?->value,
            'needsYouLabel' => $label,
            'needsYouDetail' => $label === self::FAILED_LABEL ? (WalkthroughTurn::hasFailedChecks($run) ? WalkthroughTurn::CHECKS_FAILED_DETAIL : Str::limit((string) $thread->tasks->last()?->error_log, 200)) : null,
            'isFailed' => $thread->isOpen() && self::hasFailed($thread, $run),
            'isPausedForUpdate' => $status === ThreadListStatus::Running->value && DeployDrain::holdsEverything(),
            'failureCount' => 1,
            'pullRequests' => self::pullRequestsOf($thread),
            'isPrivate' => $isPrivate,
            'isShared' => $isShared,
            'isPublic' => (bool) $thread->has_public_repo_limits,
            'isUnattended' => $thread->created_by_user_id === null,
            'isStarred' => $isStarred,
            'canDelete' => $canDelete,
            'isUnread' => $isUnread,
            'ownerInitials' => $thread->created_by_user_id !== null && $thread->created_by_user_id !== $viewer->id
                ? $thread->creator?->initials()
                : null,
            ...ThreadOriginData::for($thread),
            'lastActivityAt' => $thread->last_activity_at?->toIso8601String(),
            // A thread nobody has acted on yet is as old as its creation.
            'group' => match (true) {
                ($thread->last_activity_at ?? $thread->created_at) === null => 'older',
                ($thread->last_activity_at ?? $thread->created_at)->greaterThanOrEqualTo($startOfDay) => 'today',
                ($thread->last_activity_at ?? $thread->created_at)->greaterThanOrEqualTo($startOfWeek) => 'this_week',
                default => 'older',
            },
            'children' => $children,
        ];
    }

    /**
     * The row with where the thread stands for the viewer: `viewerState`, `isDusty`, `idleDays` and `stateLine`.
     *
     * @param  array<string, mixed>  $row
     * @param  array<int, ?Wait>  $waits
     * @param  array<int, 'fixing'|'reviewing'>  $reviewWork  what Yak still does for the review, by id of the pull request row
     * @param  list<ThreadState>  $childStates
     * @return array<string, mixed>
     */
    private static function withViewerState(array $row, Thread $thread, User $viewer, bool $isOwner, array $waits, array $reviewWork, array $childStates, CarbonInterface $now): array
    {
        $login = $viewer->github_login === null ? null : strtolower($viewer->github_login);
        $wait = $waits[$thread->id] ?? null;
        $activityAt = $thread->last_activity_at ?? $thread->created_at;
        $pullRequestEventAt = $thread->last_pull_request_event_at;
        $lastActivityAt = $pullRequestEventAt !== null && ($activityAt === null || $pullRequestEventAt->greaterThan($activityAt)) ? $pullRequestEventAt : $activityAt;
        $pullRequestRows = $thread->parent_thread_id === null && $thread->relationLoaded('children')
            ? $thread->repositories->concat($thread->children->flatMap(fn (Thread $child) => $child->repositories))
            : $thread->repositories;

        $pullRequests = [];

        foreach ($pullRequestRows as $repository) {
            if ($repository->pull_request_number !== null && $repository->pull_request_url !== null) {
                $pullRequests[] = self::pullRequestFacts($repository, $login, $reviewWork[$repository->id] ?? null);
            }
        }

        $decision = ThreadStateRule::decide([
            'isOpen' => $thread->isOpen(),
            'closedAt' => $thread->closed_at,
            'isClosedByPullRequests' => $thread->close_reason === 'pr_merged',
            'needsYouLabel' => $row['needsYouReason'] === null ? null : (is_string($row['needsYouLabel']) ? $row['needsYouLabel'] : 'Needs you'),
            'isWorking' => $row['status'] === ThreadListStatus::Running->value,
            'isQueued' => (bool) ($row['isQueued'] ?? false),
            'isRecordingWalkthrough' => $thread->getAttribute('is_recording_walkthrough') === true,
            'isFixingConflicts' => $pullRequestRows->contains(fn (ThreadRepository $repository): bool => ConflictFixes::isActive($repository)),
            'isOwner' => $isOwner,
            'ownerName' => $thread->creator?->name,
            'waitForOthersText' => $wait !== null && ! $wait['isForViewer'] ? $wait['text'] : null,
            'lastActivityAt' => $lastActivityAt,
            'dustAfterDays' => (int) ($viewer->dust_after_days ?? 7),
            'pullRequests' => $pullRequests,
            'childStates' => $childStates,
        ], $now);

        return [
            ...$row,
            'viewerState' => $decision['state']->value,
            'isDusty' => $decision['isDusty'],
            'idleDays' => $decision['idleDays'],
            'stateLine' => $decision['subline'],
        ];
    }

    /**
     * What the state rule needs to know about one pull request, as the viewer sees it.
     *
     * @param  'fixing'|'reviewing'|null  $reviewWork
     * @return PullRequestFacts
     */
    private static function pullRequestFacts(ThreadRepository $repository, ?string $login, ?string $reviewWork): array
    {
        $head = $repository->pull_request_head_sha;
        $reviews = $repository->pull_request_reviews ?? [];
        $review = $login === null ? null : ($reviews[$login] ?? null);
        $isApprovedOnHead = $review !== null && $review['state'] === 'approved' && ($head === null || $review['commitSha'] === $head);
        $isMarkedOnHead = $login !== null && $head !== null && (($repository->pull_request_reviewed_marks ?? [])[$login] ?? null) === $head;
        $requested = $repository->pull_request_requested_reviewers ?? [];

        return [
            'state' => PullRequestLinkData::fromRow($repository)['state'],
            'ciStatus' => PullRequestLinkData::fromRow($repository)['ciStatus'],
            'mergeableState' => $repository->pull_request_mergeable_state,
            'hasRequiredChecks' => (bool) $repository->base_has_required_checks,
            'isYakReviewRunning' => $reviewWork === 'reviewing',
            'isYakFixing' => $reviewWork === 'fixing',
            'isReviewedByViewer' => $isApprovedOnHead || $isMarkedOnHead,
            'isReviewRequestedFromViewer' => $login !== null && in_array($login, $requested, true),
            'hasChangesRequested' => collect($reviews)->contains(fn (array $review): bool => $review['state'] === 'changes_requested'),
            'requestedReviewers' => $requested,
        ];
    }

    /**
     * Pull request rows whose current head Yak's review still works on, keyed by row id.
     *
     * @param  Collection<int, ThreadRepository>  $repositories
     * @return array<int, bool>
     */
    public static function yakReviewingRows(Collection $repositories): array
    {
        $open = $repositories->filter(fn (ThreadRepository $repository): bool => $repository->pull_request_state === 'open' && $repository->pull_request_url !== null && $repository->pull_request_head_sha !== null);

        if ($open->isEmpty()) {
            return [];
        }

        $heads = YakTask::query()
            ->where('mode', TaskMode::Review)
            ->whereIn('status', [TaskStatus::Pending, TaskStatus::Running, TaskStatus::Retrying])
            ->whereIn('pr_url', $open->pluck('pull_request_url')->unique()->all())
            ->get(['pr_url', 'context'])
            ->map(fn (YakTask $task): string => $task->pr_url . '@' . (json_decode((string) $task->getRawOriginal('context'), true)['head_sha'] ?? ''))
            ->flip();

        return $open->filter(fn (ThreadRepository $repository): bool => $heads->has($repository->pull_request_url . '@' . $repository->pull_request_head_sha))
            ->mapWithKeys(fn (ThreadRepository $repository): array => [$repository->id => true])
            ->all();
    }

    /**
     * The repository a row names. A thread that began without one names the first repository that joined it.
     */
    private static function repoLabel(Thread $thread): string
    {
        if (! $thread->isWorkspaceOnly()) {
            return $thread->repo;
        }

        return $thread->repositories->first(fn (ThreadRepository $row): bool => $row->role === RepositoryRole::Changes && ! $row->isWorkspace())->repo ?? $thread->repo;
    }

    private static function status(Thread $thread, ?TaskRun $run): ThreadListStatus
    {
        return match (true) {
            ! $thread->isOpen() => ThreadListStatus::Closed,
            in_array($run?->getAttribute('turn_state'), ThreadTurns::ACTIVE_STATES, true), $thread->getAttribute('has_running_agents') === true => ThreadListStatus::Running,
            $thread->blocked_reason === ThreadBlockReason::WaitingForRepository => ThreadListStatus::WaitingForRepository,
            $thread->blocked_reason !== null => ThreadListStatus::Blocked,
            $thread->sandbox_state === ThreadSandboxState::Paused => ThreadListStatus::Paused,
            default => ThreadListStatus::Stopped,
        };
    }

    /**
     * @param  ?Wait  $wait
     * @return array{0: ?NeedsYouReason, 1: ?string}
     */
    private static function needsYou(Thread $thread, ?array $wait, ?TaskRun $run, User $viewer): array
    {
        $ownWait = $wait !== null && $wait['isForViewer'] ? [$wait['reason'], $wait['label']] : [null, null];

        // What the thread asks comes first; a co-owner decision is about its result, so what stops the thread comes before that.
        if ($ownWait[0] !== null && ! in_array($ownWait[0], [NeedsYouReason::CoOwner, NeedsYouReason::EarlyWarning], true)) {
            return $ownWait;
        }

        // A thread that waits for its turn or starts again goes on by itself, so nobody has to act.
        if (($thread->blocked_reason === ThreadBlockReason::RestoreFailed && $thread->start_requested_at !== null) || $thread->blocked_reason === ThreadBlockReason::WaitingForRepository || self::isQueued($thread)) {
            return [null, null];
        }

        $isOwnedByViewer = ($thread->owner_user_id ?? $thread->created_by_user_id) === $viewer->id;

        if ($thread->blocked_reason === ThreadBlockReason::RepositorySetupFailed) {
            return $isOwnedByViewer ? [NeedsYouReason::Blocked, 'Repository setup failed'] : [null, null];
        }

        if (self::hasFailed($thread, $run)) {
            // A failure needs the person who drives the thread, and for a sub-thread only once Yak has tried twice.
            $isGivenUp = $thread->parent_thread_id === null || $thread->failure_retries >= 2;

            return ActiveRequester::personIdFor($thread, $thread->tasks) === $viewer->id && $isGivenUp ? [NeedsYouReason::Blocked, self::FAILED_LABEL] : [null, null];
        }

        if ($thread->blocked_reason !== null) {
            if (! $isOwnedByViewer) {
                return [null, null];
            }

            $isTokenProblem = in_array($thread->blocked_reason, [ThreadBlockReason::AccountInvalid, ThreadBlockReason::AccountExpired], true);

            $couldNotStart = $thread->blocked_reason === ThreadBlockReason::RestoreFailed && $thread->parent_thread_id !== null && $run === null;

            return [NeedsYouReason::Blocked, match (true) {
                $isTokenProblem => 'Your token stopped working',
                $couldNotStart => SubThreadState::COULD_NOT_START,
                default => 'Blocked',
            }];
        }

        return $ownWait;
    }

    /** Whether the thread waits for a free sandbox or for its turn on an account. */
    private static function isQueued(Thread $thread): bool
    {
        return in_array($thread->blocked_reason, [ThreadBlockReason::WaitingForSandbox, ThreadBlockReason::WaitingForAccount], true);
    }

    /** Whether the latest task or the latest request failed and no newer turn runs or waits for its start. */
    private static function hasFailed(Thread $thread, ?TaskRun $run): bool
    {
        $head = $thread->tasks->last();

        return $thread->blocked_reason === null && (ThreadRequestStatus::isFailedTask($thread, $head) || ThreadRequestStatus::hasLaterRequestFailed($head?->status, $run))
            && ! in_array($run?->getAttribute('turn_state'), ThreadTurns::ACTIVE_STATES, true);
    }

    /**
     * The pull requests of a thread, and of its listed sub-threads when it is a main thread, in merge order.
     *
     * @return list<PullRequestLink>
     */
    private static function pullRequestsOf(Thread $thread): array
    {
        $rows = $thread->parent_thread_id === null && $thread->relationLoaded('children')
            ? $thread->repositories->concat($thread->children->flatMap(fn (Thread $child) => $child->repositories))
            : $thread->repositories;

        $links = [];

        foreach ($rows->filter(fn (ThreadRepository $row): bool => $row->pull_request_number !== null && $row->pull_request_url !== null)
            ->sortBy([fn (ThreadRepository $a, ThreadRepository $b): int => ($a->merge_position ?? PHP_INT_MAX) <=> ($b->merge_position ?? PHP_INT_MAX), fn (ThreadRepository $a, ThreadRepository $b): int => $a->id <=> $b->id]) as $row) {
            $links[] = PullRequestLinkData::fromRow($row);
        }

        return $links;
    }

    /**
     * One row for failed threads of one title, with how many there are. The row that needs the viewer stands for the group.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function withFailuresGrouped(array $rows): array
    {
        $groups = [];

        foreach ($rows as $index => $row) {
            if ($row['isFailed'] === true) {
                $groups[Str::lower(trim((string) $row['title']))][] = $index;
            }
        }

        foreach ($groups as $indexes) {
            if (count($indexes) < 2) {
                continue;
            }

            $needy = array_values(array_filter($indexes, fn (int $index): bool => $rows[$index]['needsYouReason'] !== null));
            $repoWork = array_reduce($indexes, fn (array $work, int $index): array => self::mergedRepoWork($work, $rows[$index]['repoWork']), []);
            $rows[$indexes[0]] = [...$rows[$needy[0] ?? $indexes[0]], 'failureCount' => count($indexes), 'repoWork' => $repoWork];

            foreach (array_slice($indexes, 1) as $index) {
                unset($rows[$index]);
            }
        }

        return array_values($rows);
    }

    /**
     * Whether the latest turn finished after the viewer last opened the thread. A thread the viewer never opened
     * is unread only when the viewer started it, so a teammate's finished thread does not light up the Everyone tab.
     */
    private static function isUnread(?TaskRun $run, mixed $lastSeenAt, bool $isStartedByViewer): bool
    {
        if ($run === null || ! in_array($run->getAttribute('turn_state'), [TurnState::Completed, TurnState::Failed, TurnState::StoppedByGuard], true)) {
            return false;
        }

        $finishedAt = $run->finished_at ?? $run->updated_at;

        return $lastSeenAt === null ? $isStartedByViewer : ($finishedAt !== null && $finishedAt->greaterThan($lastSeenAt));
    }
}
