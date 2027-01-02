<?php

namespace App\Services\Threads;

use App\Enums\CoOwnerRequestStatus;
use App\Enums\ErrorFixSection;
use App\Enums\IdeaState;
use App\Enums\NeedsYouReason;
use App\Enums\RepositoryRole;
use App\Enums\ReviewState;
use App\Enums\StackThreadMessageKind;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadAccessRequestStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadListFilter;
use App\Enums\ThreadListStatus;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadSource;
use App\Enums\ThreadState;
use App\Enums\ThreadVisibility;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Http\Resources\Projects\ProjectRefData;
use App\Http\Resources\Projects\SidebarProjectsData;
use App\Http\Resources\Redesign\PullRequestLinkData;
use App\Http\Resources\ThreadOriginData;
use App\Http\Resources\ThreadReviewsData;
use App\Models\ActionRun;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\Scopes\VisibleThreadScope;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadAccessRequest;
use App\Models\ThreadAgent;
use App\Models\ThreadPlanPart;
use App\Models\ThreadRepository;
use App\Models\ThreadSnooze;
use App\Models\ThreadStar;
use App\Models\ThreadTurnMessage;
use App\Models\ThreadView;
use App\Models\User;
use App\Models\YakTask;
use App\Services\DeployDrain;
use App\Services\Stacks\SubThreadState;
use App\Services\Tasks\TaskStopSummary;
use App\Services\Threads\ExistingWork\OpenWorkList;
use App\Services\Threads\PullRequests\ConflictFixes;
use App\Services\Threads\Reviews\FeedbackWaits;
use App\Services\Threads\Reviews\ReviewWork;
use App\Services\Walkthroughs\WalkthroughTurn;
use App\Support\Markdown;
use App\Support\ThreadListOptions;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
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
 * `takenOver: bool` and `canClose: bool` (whether the sub-thread is open and the viewer may close it, as the close route decides); a root row has none of them.
 *
 * An open root row the viewer snoozed also has `snoozedUntil: string`. With `withSidebarExtras` those rows are in `snoozed`, soonest back first, instead of the other lists, and the badge leaves them out; elsewhere they stay where they were.
 *
 * A root row in a project also has `project`: the project as {@see ProjectRefData} says it. With `withSidebarExtras` the response has `projects`: the viewer's own ones for the sidebar, {@see SidebarProjectsData}.
 *
 * With `withSidebarExtras`, a thread that was started from an idea is not a row of its own while its idea is in the same list: it is in `builds` of the idea, which only then has that key, {@see withBuildsUnderIdeas()}.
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
 * @phpstan-import-type ReviewWorkState from ReviewWork
 * @phpstan-import-type FeedbackWait from FeedbackWaits
 *
 * The facets count the tab's rows; a picked source or starter without rows is appended with count 0.
 */
class ThreadList
{
    public const LIKE_ESCAPE = '!';

    /**
     * The key of the filter "No owner". It travels with the picked starters, so saved views keep it, but it narrows the
     * list on its own: the thread must be without an owner and match a picked starter.
     */
    public const NO_OWNER_KEY = 'no_owner';

    /** The label of a thread whose latest task failed; a new task in the thread clears it. */
    private const FAILED_LABEL = 'Failed';

    private const BLOCKED_LABEL = 'Blocked';

    /** shortcut: the group looks at the newest threads only, so an older question can be missing; ask for the asking ones first once a team has this many. */
    private const NEEDS_OWNER_LIMIT = 100;

    private const TOKEN_LABEL = 'Your token stopped working';

    private const REVIEW_COLUMNS = 'id,thread_id,repo,role,pull_request_state,pull_request_number,pull_request_url,pull_request_is_draft,pull_request_reviews,pull_request_mergeable_state,pull_request_opened_at,pull_request_head_sha,ci_status,ci_finished_at,merge_position,additions,deletions,changed_files,conflict_fix_state,conflict_fix_run_id';

    /** The columns a row needs for its pull request numbers, without the review data. */
    private const ROW_COLUMNS = self::REVIEW_COLUMNS . ',pull_request_requested_reviewers,pull_request_reviewed_marks,base_has_required_checks,last_pushed_sha,pull_request_closed_at';

    /**
     * @param  list<string>  $sources
     * @param  list<string>  $starters
     * @param  list<string>  $repos
     * @param  bool  $withReviewCount  false for callers that discard `reviewCount`, which skips its queries
     * @param  bool  $withSidebarExtras  true only for the web sidebar, which alone shows `merged` and `unthreadedPullRequests`
     * @param  bool  $withReviewWork  false for callers that read neither `viewerState`, `attentionCount` nor the `state` of a sub-thread, which skips the queries behind them
     * @return array{starred: list<array<string, mixed>>, needsYou: list<array<string, mixed>>, threads: list<array<string, mixed>>, needsOwner?: list<array<string, mixed>>, errorFixes?: list<array<string, mixed>>, snoozed?: list<array<string, mixed>>, needsYouCount: int, reviewCount: int, review?: array{needsGitHubLink: bool, backToYou: list<array<string, mixed>>, notReviewed: list<array<string, mixed>>, withYak: list<array<string, mixed>>, approved: list<array<string, mixed>>}, hasAnyThreads: bool, facets: array{sources: list<array{key: string, label: string, count: int}>, starters: list<array{key: string, name: string, avatarUrl: ?string, count: int}>, repos: list<array{key: string, count: int, workingCount: int}>}, attentionCount: int, grouping: string, arrangement: object, collapsedGroups: list<string>, merged?: list<array<string, mixed>>, unthreadedPullRequests?: array<string, mixed>}
     */
    public static function for(User $user, ThreadListFilter $filter = ThreadListFilter::Mine, ?string $search = null, array $sources = [], array $starters = [], bool $withReviewCount = true, array $repos = [], bool $withSidebarExtras = false, bool $withReviewWork = true): array
    {
        // The Review tab lists every open pull request, whatever the state of its thread.
        $status = match ($filter) {
            ThreadListFilter::Closed => 'closed',
            ThreadListFilter::Review => null,
            default => 'open',
        };
        $searchText = trim($search ?? '');
        $quietIdeaIds = self::quietIdeaIds($user);
        // A search finds an idea wherever it is, also one that rests or was let go.
        $roots = self::rootsQuery($user, $status, $filter === ThreadListFilter::Review)
            ->when($status === 'open' && $searchText === '', fn (Builder $query) => self::withoutQuietIdeas($query, $quietIdeaIds))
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
        $mineRoots = $isOtherTab && $status === 'open' && $filter !== ThreadListFilter::Review ? self::mineRoots($user, $quietIdeaIds) : null;
        // Mine threads the tab does not list are built in the same pass as the tab, so the badge needs no second one.
        $extraRoots = $mineRoots?->reject(fn (Thread $mine): bool => $roots->contains('id', $mine->id))->values() ?? collect();
        $hasOwnerGroup = $withSidebarExtras && ! $isOtherTab;

        if ($hasOwnerGroup) {
            $extraRoots = self::rootsWithoutOwner($user, $roots, $quietIdeaIds);
            $errorRoots = self::errorRoots($user, $roots);
        }

        $errorRoots ??= collect();

        $builtRows = self::rows($extraRoots->isEmpty() && $errorRoots->isEmpty() ? $roots : $roots->concat($extraRoots)->concat($errorRoots), $user, withSidebarExtras: $withSidebarExtras, withReviewWork: $withReviewWork);
        $rows = array_slice($builtRows, 0, $roots->count());
        $ownerlessRows = array_slice($builtRows, $roots->count(), $extraRoots->count());
        $errorFixes = $hasOwnerGroup ? self::errorFixRows($rows, $roots, $user, array_slice($builtRows, $roots->count() + $extraRoots->count()), $errorRoots) : [];
        $errorFixes = array_values(array_filter($errorFixes, fn (array $row): bool => ErrorFixSection::from($row['section'])->isOpenError()));
        // A search shows each thread it finds as a row of its own.
        $hasBuildsUnderIdeas = $withSidebarExtras && $searchText === '' && $filter !== ThreadListFilter::Review;
        $ownRows = array_column($rows, null, 'id');
        $rows = $hasBuildsUnderIdeas ? self::withBuildsUnderIdeas($rows, $roots) : $rows;
        $rows = $filter === ThreadListFilter::Review ? $rows : self::withFailuresGrouped($rows);
        $summaries = $filter === ThreadListFilter::Review ? self::reviewSummaries($roots, $user) : [];

        $needsYouCount = count(array_filter($rows, fn (array $row): bool => $row['needsYouReason'] !== null));
        // Only the web sidebar has a place for snoozed threads, so only there they leave the lists and the badge.
        $isAwake = fn (array $row): bool => ! $withSidebarExtras || ! isset($row['snoozedUntil']);
        // The badge counts the viewer's whole Mine set, whatever tab, search or filter is showing.
        $allMineRoots = $mineRoots ?? ($isOtherTab ? self::mineRoots($user, $quietIdeaIds) : $roots);
        $mineRows = match (true) {
            ! $isOtherTab => $rows,
            $mineRoots !== null => self::mineRowsOf($builtRows, $roots->concat($extraRoots), $mineRoots),
            default => self::rows($allMineRoots, $user),
        };
        $attentionCount = self::attentionCountOf($isOtherTab ? self::asListedInMine($mineRows, $allMineRoots, $withSidebarExtras) : $mineRows, $isAwake);
        // They wait for anybody, so neither count includes them.
        $needsOwner = $hasOwnerGroup ? self::needsOwnerRows($ownerlessRows, $extraRoots, $user) : [];
        // A filter and its counts look at an idea and each of its builds on their own, as a build can have another starter, source or repository.
        $rows = array_merge(...array_map(fn (array $row): array => isset($row['builds']) ? [$ownRows[$row['id']], ...array_reverse($row['builds'])] : [$row], $rows));
        // A build stands under its idea and failed threads of one title share a row, but each can be in another project, so each counts for its own.
        $mineRows = $isOtherTab ? $mineRows : array_values($ownRows);
        // The list shows an error only while the viewer snoozes it.
        $snoozedErrors = array_filter($errorFixes, fn (array $row): bool => ! $isAwake($row));
        $facets = self::withPickedKeys(self::facets(array_values(array_column([...$rows, ...$needsOwner, ...$snoozedErrors], null, 'id')), $user, withNoOwner: $withSidebarExtras), $sources, $starters, $repos);
        $isWithoutOwnerOnly = in_array(self::NO_OWNER_KEY, $starters, true);
        $starters = array_values(array_diff($starters, [self::NO_OWNER_KEY]));

        // ponytail: filters the whole tab in memory; move to whereSources / whereStarters / whereRepos in SQL once the list paginates.
        $isPicked = fn (array $row): bool => ($sources === [] || in_array($row['source']['key'], $sources, true))
            && ($starters === [] || in_array($row['starter']['key'], $starters, true))
            && (! $isWithoutOwnerOnly || $row['hasNoOwner'])
            && ($repos === [] || array_intersect(array_keys($row['repoWork']), $repos) !== []);
        $rows = array_filter($rows, $isPicked);
        $rows = array_map(self::withoutListKeys(...), $hasBuildsUnderIdeas ? self::withBuildsUnderIdeas(array_values($rows), $roots) : $rows);
        $needsOwner = array_values(array_map(self::withoutListKeys(...), array_filter($needsOwner, $isPicked)));
        $errorFixes = array_values(array_map(self::withoutListKeys(...), array_filter($errorFixes, $isPicked)));
        $snoozed = array_values(array_filter(array_column([...$errorFixes, ...$rows, ...$needsOwner], null, 'id'), fn (array $row): bool => ! $isAwake($row)));
        usort($snoozed, fn (array $a, array $b): int => $a['snoozedUntil'] <=> $b['snoozedUntil']);
        $rows = array_filter($rows, $isAwake);
        $needsOwner = array_values(array_filter($needsOwner, $isAwake));
        $errorFixes = array_values(array_filter($errorFixes, $isAwake));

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
            'grouping' => in_array($user->thread_list_grouping, ThreadListOptions::GROUPINGS, true) ? $user->thread_list_grouping : 'state',
            // The second level, the order and what a row shows, as far as the person chose them.
            'arrangement' => (object) ($user->list_arrangements['threads'] ?? []),
            // Merged starts folded until the person chooses otherwise.
            'collapsedGroups' => $user->thread_list_collapsed === null ? ['state:merged'] : array_values(array_filter($user->thread_list_collapsed, is_string(...))),
        ];

        if ($withSidebarExtras && $filter === ThreadListFilter::Mine && $searchText === '') {
            $response['merged'] = array_values(array_map(self::withoutListKeys(...), array_filter(self::rows(self::recentlyMergedRoots($user), $user), $isPicked)));
            $response['unthreadedPullRequests'] = self::unthreadedPullRequests($user);
        }

        if ($withSidebarExtras) {
            $response['projects'] = SidebarProjectsData::for($user, array_filter($mineRows, $isAwake));
        }

        if ($needsOwner !== []) {
            $response['needsOwner'] = $needsOwner;
        }

        if ($errorFixes !== []) {
            $response['errorFixes'] = $errorFixes;
        }

        if ($snoozed !== []) {
            $response['snoozed'] = $snoozed;
        }

        if ($review !== null) {
            $response['review'] = $review;
        }

        return $response;
    }

    /**
     * The open threads that nobody owns and the list does not have yet, each with the viewer as its owner: a row then
     * says what its thread would ask of the viewer after a claim. That owner is never saved. A thread that is quiet
     * longer than the viewer's dust setting is left out here, before its row is built, as this runs for every page and
     * nobody closes these threads. One that may ask a question, itself or in a sub-thread, stays: its row decides.
     *
     * @param  Collection<int, Thread>  $listed
     * @param  list<int>  $quietIdeaIds
     * @return Collection<int, Thread>
     */
    private static function rootsWithoutOwner(User $user, Collection $listed, array $quietIdeaIds): Collection
    {
        $dustAfterDays = (int) ($user->dust_after_days ?? 7);
        $quietSince = now()->subDays($dustAfterDays);
        $mayAsk = function (Builder $threads): void {
            $threads->whereNotNull('open_questions')
                ->orWhereHas('tasks', fn (Builder $tasks) => $tasks->where('status', TaskStatus::AwaitingClarification));
        };

        return self::withoutClosing(self::rootsQuery($user, 'open'))
            ->when($dustAfterDays > 0, fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereRaw('coalesce(threads.last_activity_at, threads.created_at) > ?', [$quietSince])
                ->orWhere('last_pull_request_event_at', '>', $quietSince)
                ->orWhere($mayAsk)
                ->orWhereHas('children', fn (Builder $children) => $children->where($mayAsk))
                ->orWhereIn('threads.id', StackThreadMessage::query()->where('kind', StackThreadMessageKind::Question)->select('root_thread_id'))))
            ->whereNull('owner_user_id')
            ->whereNull('created_by_user_id')
            // Those have a group of their own.
            ->whereNot(ErrorFixes::startedByError(...))
            // A private thread loses its owner when their account is deleted, and nobody can claim it.
            ->where('visibility', ThreadVisibility::Team)
            // A review ends on its pull request, and that has an author.
            ->whereDoesntHave('tasks', fn (Builder $tasks) => $tasks->where('mode', TaskMode::Review))
            ->where(fn (Builder $query) => self::withoutQuietIdeas($query, $quietIdeaIds))
            ->whereKeyNot($listed->pluck('id')->all())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            // Without a dust setting nothing leaves by itself.
            ->limit(self::NEEDS_OWNER_LIMIT)
            ->get()
            ->each(fn (Thread $root) => self::showAsOwnedBy($root, $user));
    }

    /**
     * Gives the loaded thread the viewer as its owner, so that its row says what it would ask of them. Never saved.
     */
    private static function showAsOwnedBy(Thread $root, User $user): void
    {
        $root->owner_user_id = $user->id;
        $root->unsetRelation('owner');
        // A sub-thread asks its main thread who the owner is, and must hear of this one.
        $root->children->each(fn (Thread $child) => $child->setRelation('root', $root));
    }

    /**
     * The open error threads that may ask for something and that the list does not have yet, each shown as the viewer's
     * own. Its real owner is in the relation `errorOwner`.
     *
     * @param  Collection<int, Thread>  $listed
     * @return EloquentCollection<int, Thread>
     */
    private static function errorRoots(User $user, Collection $listed): EloquentCollection
    {
        return self::withoutClosing(self::rootsQuery($user, 'open'))
            ->where(ErrorFixes::startedByError(...))
            ->where(ErrorFixes::mayAskForSomething(...))
            ->whereKeyNot($listed->pluck('id')->all())
            ->with('owner:id,name')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(ErrorFixes::LIMIT)
            ->get()
            ->each(fn (Thread $root) => self::showErrorAsOwnedBy($root, $user));
    }

    private static function showErrorAsOwnedBy(Thread $root, User $user): void
    {
        $root->setRelation('errorOwner', $root->owner);
        self::showAsOwnedBy($root, $user);
    }

    /**
     * Whether the Open view of Observations puts this open thread under "Nothing to merge" now, also while its close is queued.
     */
    public static function hasNothingToMerge(Thread $thread, User $user): bool
    {
        $roots = self::rootsQuery($user, 'open')->whereKey($thread->id)->with('owner:id,name')->get()
            ->each(fn (Thread $root) => self::showErrorAsOwnedBy($root, $user));
        $built = self::errorFixRows([], collect(), $user, self::rows($roots, $user, withSidebarExtras: true), $roots);

        return ($built[0]['section'] ?? null) === ErrorFixSection::Nothing->value;
    }

    /**
     * The rows of the error threads, those of the viewer's own list included, each with its section, its kind and its
     * owner. They are for everybody, so a row that is not the viewer's says what it asks of anybody.
     *
     * @param  list<array<string, mixed>>  $listedRows  one per root in `$listed`
     * @param  Collection<int, Thread>  $listed
     * @param  list<array<string, mixed>>  $rows  one per root in `$roots`
     * @param  Collection<int, Thread>  $roots
     * @return list<array<string, mixed>>
     */
    private static function errorFixRows(array $listedRows, Collection $listed, User $user, array $rows, Collection $roots): array
    {
        $candidateIds = $listed->whereNull('created_by_user_id')->pluck('id')->all();
        $listedIds = $candidateIds === [] ? [] : ErrorFixes::open($user)->whereKey($candidateIds)->pluck('threads.id')->all();
        $keptOpenIds = ThreadFamilyWork::keptOpenByPerson($listed->whereIn('id', $listedIds)->concat($roots));
        $errorRows = [];

        foreach ($listed->values() as $index => $root) {
            if (in_array($root->id, $listedIds, true)) {
                $errorRows[] = self::errorFixRow($listedRows[$index], $root, $root->owner, $user, in_array($root->id, $keptOpenIds, true));
            }
        }

        foreach ($roots->values() as $index => $root) {
            $owner = $root->getRelation('errorOwner');
            $errorRows[] = [...self::errorFixRow($rows[$index], $root, $owner, $user, in_array($root->id, $keptOpenIds, true)), 'stateLine' => self::lineForAnybody($rows[$index])];
        }

        return $errorRows;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function errorFixRow(array $row, Thread $root, ?User $owner, User $viewer, bool $isKeptOpen = false): array
    {
        return [
            ...$row,
            'section' => ErrorFixes::section($row, $root, $isKeptOpen)->value,
            'errorKind' => ErrorFixes::kind($root),
            'errorOwner' => ErrorFixes::ownerOf($owner, $viewer),
            'hasNoOwner' => $owner === null,
        ];
    }

    /**
     * Every error thread for the Open view of Observations: the open ones, and those that closed because their pull request merged
     * within the Merged window.
     *
     * @return array{rows: list<array<string, mixed>>, quiet: list<array<string, mixed>>, quietCount: int}
     */
    public static function errorFixesFor(User $user): array
    {
        $roots = self::errorRoots($user, collect());
        $merged = self::rootsQuery($user, 'closed')
            ->where(ErrorFixes::startedByError(...))
            ->with('owner:id,name')
            ->where('close_reason', 'pr_merged')
            ->where('closed_at', '>=', now()->subHours(ThreadStateRule::MERGED_HOURS))
            ->orderByDesc('closed_at')
            ->limit(ErrorFixes::LIMIT)
            ->get();
        $built = self::errorFixRows([], collect(), $user, self::rows($roots, $user, withSidebarExtras: true), $roots);
        $rows = [];
        $quiet = [];

        foreach ($roots->values() as $index => $root) {
            if ($built[$index]['section'] === ErrorFixSection::Nothing->value) {
                $quiet[] = ErrorFixes::quietRow($root, $user, $root->getRelation('errorOwner'));
            } else {
                $rows[] = self::withoutListKeys($built[$index]);
            }
        }

        $mergedRows = self::rows($merged, $user);

        foreach ($merged->values() as $index => $root) {
            $rows[] = self::withoutListKeys([...self::errorFixRow($mergedRows[$index], $root, $root->owner, $user), 'section' => ErrorFixSection::Done->value]);
        }

        $older = ErrorFixes::quiet($user);

        return ['rows' => $rows, 'quiet' => array_slice([...$quiet, ...$older['threads']], 0, ErrorFixes::QUIET_LIMIT), 'quietCount' => count($quiet) + $older['count']];
    }

    /**
     * The rows of the threads that nobody owns and that wait for a person: they ask something, failed, have a pull
     * request to review, or are finished or merged. All but the ones that ask something leave once they are quiet.
     * Failures of one title keep a row each, as a claim is for one thread.
     *
     * @param  list<array<string, mixed>>  $rows  one per root
     * @param  Collection<int, Thread>  $roots
     * @return list<array<string, mixed>>
     */
    private static function needsOwnerRows(array $rows, Collection $roots, User $user): array
    {
        $dustAfterDays = (int) ($user->dust_after_days ?? 7);
        $waiting = [];

        foreach ($rows as $index => $row) {
            $isAsking = $row['needsYouReason'] !== null && $row['needsYouReason'] !== NeedsYouReason::Blocked->value;
            $isQuiet = $dustAfterDays > 0 && ($row['idleDays'] ?? 0) >= $dustAfterDays;
            $hasStarted = $roots[$index]?->getAttribute('latest_run_id') !== null;
            $state = ThreadState::from($row['viewerState']);

            if ($isAsking || ($hasStarted && ! $isQuiet && ($state->isImportant() || $state === ThreadState::Merged))) {
                $waiting[] = [...$row, 'hasNoOwner' => true, 'stateLine' => self::lineForAnybody($row) ?? 'Finished'];
            }
        }

        return $waiting;
    }

    /**
     * What a row that is not the viewer's asks of anybody.
     *
     * @param  array<string, mixed>  $row
     */
    private static function lineForAnybody(array $row): ?string
    {
        return match (true) {
            $row['needsYouReason'] === NeedsYouReason::Question->value => 'Asks a question',
            str_ends_with((string) $row['needsYouLabel'], self::TOKEN_LABEL) => 'Blocked',
            $row['viewerState'] === ThreadState::ReviewForYou->value => 'To review',
            default => $row['stateLine'],
        };
    }

    /**
     * The viewer's open Mine roots, review requests included.
     *
     * @param  list<int>  $quietIdeaIds
     * @return Collection<int, Thread>
     */
    private static function mineRoots(User $user, array $quietIdeaIds): Collection
    {
        return self::withoutQuietIdeas(self::rootsQuery($user, 'open'), $quietIdeaIds)->where(fn (Builder $query) => self::mine($query, $user)->orWhere(fn (Builder $query) => self::asksForReviewFrom($query, $user)))->get();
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
     * @param  Closure(array<string, mixed>): bool  $isAwake
     */
    private static function attentionCountOf(array $rows, Closure $isAwake): int
    {
        return count(array_filter($rows, fn (array $row): bool => $isAwake($row) && ThreadState::from($row['viewerState'])->countsTowardBadge()));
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
                'tasks' => fn ($query) => $query->select(['id', 'thread_id', 'status', 'mode', 'started_by_user_id', 'dispatched_at', 'completed_at', 'stop_summary', DB::raw('SUBSTR(error_log, 1, 300) AS error_log')])->orderBy('id'),
                'children' => function (Relation $relation) use ($user, $status, $withReviewData): void {
                    self::scopeChildren($relation, $user, $status);

                    if ($withReviewData) {
                        $relation->getQuery()->addSelect(['latest_turn_state' => self::latestTurnState()]);
                    }
                },
                'children.tasks' => fn ($query) => $query->select(['id', 'thread_id', 'status', 'started_by_user_id', 'completed_at', 'stop_summary', DB::raw('SUBSTR(error_log, 1, 300) AS error_log')])->orderBy('id'),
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
        // A closed thread never shows why its last request failed.
        $openRunIds = $threads->filter(fn (Thread $thread): bool => $thread->isOpen())->map(fn (Thread $thread): mixed => $thread->getAttribute('latest_run_id'))->all();
        $failedRunIds = $runs->filter(fn (TaskRun $run): bool => $run->endedInError() && in_array($run->id, $openRunIds))->keys()->all();

        if ($failedRunIds !== []) {
            TaskRun::query()->whereIn('id', $failedRunIds)->get(['id', 'turn_state', 'assistant_turns', 'agent_started_at', 'finished_at', 'recorded_cost_usd', 'error_message', 'runner_failure', 'last_result_event'])->each(fn (TaskRun $run) => $runs->get($run->id)?->setAttribute('failure_summary', TaskStopSummary::forRun($run)['summary']));
        }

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
     * @param  bool  $withReviewWork  whether the states know what is left of Yak's reviews
     * @return list<array<string, mixed>>
     */
    private static function rows(Collection $roots, User $user, bool $withSidebarExtras = false, bool $withReviewWork = true): array
    {
        if ($roots->isEmpty()) {
            return [];
        }

        $all = $roots->concat($roots->flatMap(fn (Thread $root) => $root->children));
        (new EloquentCollection($all->all()))->loadMissing(['ownerDevice.user:id,name', 'owner:id,name', 'project']);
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

        $snoozes = ThreadSnooze::query()
            ->where('user_id', $user->id)
            ->whereIn('thread_id', $roots->pluck('id')->all())
            ->pluck('snoozed_until', 'thread_id');

        $startOfDay = now()->startOfDay();
        $startOfWeek = now()->startOfWeek();
        $waits = ThreadWaits::for($all, $user);
        ThreadRepository::loadChecksSettings($all->flatMap(fn (Thread $thread) => $thread->repositories));
        $accessRequests = self::accessRequestLabels($roots, $user);
        $openReviews = $withReviewWork ? ReviewWork::openReviews($all->flatMap(fn (Thread $thread) => $thread->repositories)) : [];
        $reviewWork = $openReviews === [] ? [] : ReviewWork::for($all
            // A main thread that works says so itself; a sub-thread's work must also reach the row of its main thread.
            ->filter(fn (Thread $thread): bool => $thread->isOpen() && ($thread->isChild() || self::status($thread, $runs->get($thread->getAttribute('latest_run_id'))) !== ThreadListStatus::Running))
            ->flatMap(fn (Thread $thread) => $thread->repositories), $openReviews);
        $feedback = $withReviewWork ? FeedbackWaits::for($all->filter(fn (Thread $thread): bool => $thread->isOpen())->flatMap(fn (Thread $thread) => $thread->repositories), $user) : [];
        $subThreads = SubThreadState::for($all->filter(fn (Thread $thread): bool => $thread->isChild())->values(), $user, $waits, $reviewWork);
        $researchParentIds = $roots->filter(fn (Thread $root): bool => $root->isResearchChild())->pluck('parent_thread_id')->all();
        $researchParentFlags = $researchParentIds === [] ? collect() : Thread::query()->withoutGlobalScopes()->whereIn('id', $researchParentIds)->pluck('has_public_repo_limits', 'id');
        $ownedIds = $all->isEmpty() ? [] : array_flip(Thread::query()->withoutGlobalScopes()->whereIn('id', $all->pluck('id')->all())->where(fn (Builder $query) => self::mine($query, $user))->pluck('id')->all());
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
                'canClose' => $child->isOpen(),
            ])->all());
            $children = array_values($root->children->values()->map(fn (Thread $child, int $index): array => self::withViewerState($children[$index], $child, $user, isset($ownedIds[$child->id]), $waits, $reviewWork, [], $now, feedback: $feedback))->all());
            $row = self::row($root, $runs, $seen, $user, $startOfDay, $startOfWeek, $isPrivate, $isShared, $children, in_array($root->id, $starredIds, true), true, $waits[$root->id]);

            if ($root->isChild()) {
                $row = [...$row, ...self::subThreadKeys($root, $subThreads[$root->id]), 'isPublic' => $root->isResearchChild() ? (bool) $researchParentFlags->get($root->parent_thread_id) : (bool) $root->has_public_repo_limits];
            }

            if ($row['needsYouReason'] === null && $root->isOpen() && isset($accessRequests[$root->id])) {
                $row['needsYouReason'] = NeedsYouReason::AccessRequest->value;
                $row['needsYouLabel'] = $accessRequests[$root->id];
            }

            $needyChildren = array_values(array_filter($children, fn (array $child): bool => $child['needsYouReason'] !== null));

            if ($row['needsYouReason'] === null && $needyChildren !== []) {
                $count = count($needyChildren);
                $row['needsYouReason'] = $needyChildren[0]['needsYouReason'];
                $row['needsYouLabel'] = match (true) {
                    $count > 1 => $count . ' sub-threads need you',
                    $needyChildren[0]['needsYouReason'] === NeedsYouReason::Question->value => $needyChildren[0]['name'] . ' asks you',
                    $needyChildren[0]['needsYouLabel'] === SubThreadState::COULD_NOT_START => SubThreadState::COULD_NOT_START . ': ' . $needyChildren[0]['name'],
                    default => $needyChildren[0]['name'] . ': ' . ($needyChildren[0]['state'] === 'needs_you' ? $needyChildren[0]['stateText'] : $needyChildren[0]['needsYouLabel']),
                };
                $row['needsYouDetail'] = $count === 1 ? $needyChildren[0]['needsYouDetail'] : null;
            }

            $snoozedUntil = $root->isOpen() ? $snoozes->get($root->id) : null;
            $isBackFromSnooze = $snoozedUntil !== null && ! $snoozedUntil->greaterThan($now) && ! $seen->get($root->id)?->greaterThanOrEqualTo($snoozedUntil);

            $row['isAsking'] = $waits[$root->id] !== null || $root->children->contains(fn (Thread $child): bool => $waits[$child->id] !== null);
            $row['isUnread'] = $row['isUnread'] || in_array(true, array_column($children, 'isUnread'), true);
            // An idle sub-thread that is not the viewer's waits for no answer, so for its main thread it counts as closed.
            $childStates = array_values($root->children->values()->map(fn (Thread $child, int $index): ThreadState => $children[$index]['viewerState'] === ThreadState::WaitingOnOthers->value && $waits[$child->id] === null
                ? ThreadState::Closed
                : ThreadState::from($children[$index]['viewerState']))->all());
            $row = self::withViewerState($row, $root, $user, isset($ownedIds[$root->id]) || (! $root->isChild() && $root->owner_user_id === $user->id), $waits, $reviewWork, $childStates, $now, $isBackFromSnooze, $feedback);

            if ($snoozedUntil?->greaterThan($now)) {
                $row['snoozedUntil'] = $snoozedUntil->toIso8601String();
            } elseif ($isBackFromSnooze) {
                $row['isUnread'] = true;
                $row['stateLine'] = $row['needsYouReason'] === null ? 'Back from snooze' : $row['stateLine'];
            }

            if ($root->project !== null) {
                $row['project'] = ProjectRefData::for($root->project);
            }

            if ($withSidebarExtras && $root->isOpen()) {
                $row['startedAt'] = $root->created_at?->toIso8601String();
            }

            $rows[] = $row;
        }

        return $withSidebarExtras ? self::withReviewGlyphs($rows, $openReviews) : $rows;
    }

    /**
     * The rows as the Mine tab has them, for the badge that every tab shows.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  Collection<int, Thread>  $threads  the threads of the rows
     * @return list<array<string, mixed>>
     */
    private static function asListedInMine(array $rows, Collection $threads, bool $withSidebarExtras): array
    {
        return self::withFailuresGrouped($withSidebarExtras ? self::withBuildsUnderIdeas($rows, $threads) : $rows);
    }

    /**
     * Moves each build into the row of the idea it was started from, oldest first, when both are in the list. A build that
     * the viewer starred or snoozed keeps its own place, and so do the builds of a snoozed idea.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  Collection<int, Thread>  $threads  the threads of the rows
     * @return list<array<string, mixed>>
     */
    private static function withBuildsUnderIdeas(array $rows, Collection $threads): array
    {
        $ideaIds = $threads->where('is_idea', true)->pluck('public_id', 'id');
        $ideaOfBuild = $threads->where('is_idea', false)->whereNotNull('idea_thread_id')
            ->mapWithKeys(fn (Thread $build): array => [$build->public_id => $ideaIds->get($build->idea_thread_id)])->filter()->all();
        $places = array_flip(array_column($rows, 'id'));
        $builds = [];

        foreach ($rows as $index => $row) {
            $place = $places[$ideaOfBuild[$row['id']] ?? ''] ?? null;

            if ($place !== null && ! $row['isStarred'] && ! isset($row['snoozedUntil']) && ! isset($rows[$place]['snoozedUntil'])) {
                $builds[$place][] = $row;
                unset($rows[$index]);
            }
        }

        foreach ($builds as $place => $rowsOfBuilds) {
            $rows[$place] = self::withBuilds($rows[$place], array_reverse($rowsOfBuilds));
        }

        return array_values($rows);
    }

    /**
     * The row of an idea with its builds in it. As with sub-threads, it says what the most urgent one asks or does.
     * Builds merge one by one, so one that is ready to merge counts too.
     *
     * @param  array<string, mixed>  $row
     * @param  non-empty-list<array<string, mixed>>  $builds
     * @return array<string, mixed>
     */
    private static function withBuilds(array $row, array $builds): array
    {
        $newest = collect([$row, ...$builds])->sortByDesc('lastActivityAt')->first() ?? $row;
        $own = ThreadState::from($row['viewerState']);
        $states = array_map(fn (array $build): ThreadState => ThreadState::from($build['viewerState']), $builds);
        $urgent = collect($states)
            ->reject(fn (ThreadState $state): bool => in_array($state, [ThreadState::Teleported, ThreadState::Merged, ThreadState::Closed], true))
            ->sortBy(fn (ThreadState $state): int => $state->priority())->first();
        $needy = array_values(array_filter($builds, fn (array $build): bool => $build['needsYouReason'] !== null));

        if ($row['needsYouReason'] === null && $needy !== []) {
            $name = Str::limit($needy[0]['title'], 40);
            $row['needsYouReason'] = $needy[0]['needsYouReason'];
            $row['needsYouLabel'] = match (true) {
                count($needy) > 1 => count($needy) . ' builds need you',
                $needy[0]['needsYouReason'] === NeedsYouReason::Question->value => "{$name} asks you",
                default => "{$name}: {$needy[0]['needsYouLabel']}",
            };
            $row['needsYouDetail'] = count($needy) === 1 ? $needy[0]['needsYouDetail'] : null;
            $row['isFailed'] = in_array(true, array_column($needy, 'isFailed'), true);
        }

        // An idea that waits for its next message goes on once its builds report, and has nothing of its own to say.
        $isIdle = $own === ThreadState::YourTurn && $row['stateLine'] === null && in_array($urgent, [ThreadState::YourTurn, ThreadState::Working, ThreadState::ChecksRunning], true);

        if ($urgent !== null && ($isIdle || $urgent->priority() < $own->priority())) {
            $count = count(array_filter($states, fn (ThreadState $state): bool => $state === $urgent));
            $row['viewerState'] = $urgent->value;
            $row['stateLine'] = $urgent === ThreadState::NeedsYou ? $row['needsYouLabel'] : $count . ' of ' . count($builds) . ' builds · ' . str_replace('ci ', 'CI ', strtolower($urgent->label()));
        }

        return [
            ...$row,
            'isUnread' => $row['isUnread'] || in_array(true, array_column($builds, 'isUnread'), true),
            'isDusty' => $row['isDusty'] && ! in_array(false, array_column($builds, 'isDusty'), true),
            'lastActivityAt' => $newest['lastActivityAt'],
            'group' => $newest['group'],
            'pullRequests' => array_values(array_column(array_merge($row['pullRequests'], ...array_column($builds, 'pullRequests')), null, 'url')),
            'repoWork' => array_reduce($builds, fn (array $work, array $build): array => self::mergedRepoWork($work, $build['repoWork']), $row['repoWork']),
            'builds' => $builds,
        ];
    }

    /**
     * Gives each open pull request of the rows its review glyph.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, array{holders: Collection<int, ThreadRepository>, review: ReviewRow}>  $openReviews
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
        $row = self::rows(self::rootsByKey($user, [$thread->id], $thread->status->value), $user)[0] ?? null;

        // A sub-thread's row is built as the list builds it: the root's privacy, and no delete from the list.
        if ($row !== null && $thread->parent_thread_id !== null) {
            $row['isPrivate'] = $thread->isPrivate();
            $row['isShared'] = $row['isPrivate'] && $thread->rootThread()->shares()->exists();
            $row['canDelete'] = false;
            $row['canClose'] = $thread->isOpen() && app(ThreadAccess::class)->canDrive($user, $thread);
        }

        return $row === null ? null : self::withoutListKeys($row);
    }

    /**
     * The rows of these threads, without the ones the viewer may not see. All of them have the given status.
     *
     * @param  list<int>  $threadIds
     * @param  'open'|'closed'  $status
     * @return list<array<string, mixed>>
     */
    public static function rowsFor(User $user, array $threadIds, string $status): array
    {
        return $threadIds === [] ? [] : array_map(self::withoutListKeys(...), self::rows(self::rootsByKey($user, $threadIds, $status), $user));
    }

    /**
     * @param  list<int>  $threadIds
     * @param  string  $status  the status the sub-threads in the rows have
     * @return EloquentCollection<int, Thread>
     */
    private static function rootsByKey(User $user, array $threadIds, string $status): EloquentCollection
    {
        return Thread::query()
            ->withoutVisibilityScope()
            ->visibleTo($user)
            ->whereKey($threadIds)
            ->select('threads.*')
            ->addSelect(['latest_run_id' => self::latestRunId(), 'plan_part_name' => self::planPartName()])
            ->withExists('shares as is_shared')
            ->with([
                'creator:id,name,avatar_url',
                'children.creator:id,name,avatar_url',
                'tasks' => fn ($query) => $query->select(['id', 'thread_id', 'status', 'mode', 'started_by_user_id', 'dispatched_at', 'completed_at', 'stop_summary', DB::raw('SUBSTR(error_log, 1, 300) AS error_log')])->orderBy('id'),
                'children' => fn (Relation $relation) => self::scopeChildren($relation, $user, $status),
                'children.tasks' => fn ($query) => $query->select(['id', 'thread_id', 'status', 'started_by_user_id', 'completed_at', 'stop_summary', DB::raw('SUBSTR(error_log, 1, 300) AS error_log')])->orderBy('id'),
                'repositories:' . self::ROW_COLUMNS,
                'children.repositories:' . self::ROW_COLUMNS,
            ])
            ->get();
    }

    /**
     * What only the row of a sub-thread says: its short name and its state in the words of the plan board.
     *
     * @param  SubThread  $subThread
     * @return array{name: string, stackState: string, state: string, stateText: string, takenOver: bool, needsYouReason?: null, needsYouLabel?: null, needsYouDetail?: null}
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

        return in_array($subThread['state'], SubThreadState::OVER_STATES, true) ? [...$keys, 'needsYouReason' => null, 'needsYouLabel' => null, 'needsYouDetail' => null] : $keys;
    }

    /**
     * Counts the tab's root rows by source, by starter and by repository for the filter menu. A repository also
     * counts the rows that are working now, so the menu can mark it. The rows without an owner come last among the
     * starters, when there are any.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{sources: list<array{key: string, label: string, count: int}>, starters: list<array{key: string, name: string, avatarUrl: ?string, count: int}>, repos: list<array{key: string, count: int, workingCount: int}>}
     */
    private static function facets(array $rows, User $viewer, bool $withNoOwner): array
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
        $noOwnerCount = $withNoOwner ? count(array_filter($rows, fn (array $row): bool => $row['hasNoOwner'])) : 0;

        if ($noOwnerCount > 0) {
            $starterList[] = ['key' => self::NO_OWNER_KEY, 'name' => 'No owner', 'avatarUrl' => null, 'count' => $noOwnerCount];
        }

        return ['sources' => $sourceList, 'starters' => $starterList, 'repos' => $repoList];
    }

    /**
     * The repositories a thread works in (its own, those it changes, and those of its sub-threads; never a context
     * repository or the workspace and unknown placeholders), each with whether a thread working in it is running.
     * Only the list's facets and repository filter read it: it leaves the row before the list is sent, as `hasNoOwner` does.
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
    private static function withoutListKeys(array $row): array
    {
        unset($row['repoWork'], $row['hasNoOwner'], $row['newReplyAt'], $row['lastTurnState'], $row['isAsking']);

        foreach (['children', 'builds'] as $key) {
            if (isset($row[$key]) && is_array($row[$key])) {
                $row[$key] = array_map(self::withoutListKeys(...), $row[$key]);
            }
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
                $key === self::NO_OWNER_KEY => ['name' => 'No owner', 'avatarUrl' => null],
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
     * Leaves out the ideas that were let go and those that rest quietly, {@see quietIdeaIds()}.
     *
     * @param  Builder<Thread>  $query
     * @param  list<int>  $quietIdeaIds
     * @return Builder<Thread>
     */
    private static function withoutQuietIdeas(Builder $query, array $quietIdeaIds): Builder
    {
        return $query->whereNull('threads.idea_let_go_at')->whereNotIn('threads.id', $quietIdeaIds);
    }

    /**
     * The open ideas that rest and ask nothing of the viewer.
     *
     * @return list<int>
     */
    private static function quietIdeaIds(User $user): array
    {
        $resting = app(ThreadIdeas::class)->visibleTo($user)->ideaIn(IdeaState::Resting)->where('threads.status', 'open')->with('children')->get();
        $family = $resting->concat($resting->flatMap(fn (Thread $idea) => $idea->children));
        $waits = $family->isEmpty() ? [] : ThreadWaits::for($family, $user);
        $askingIds = $family->filter(fn (Thread $thread): bool => ($waits[$thread->id]['isForViewer'] ?? false) === true)->map(fn (Thread $thread): int => $thread->parent_thread_id ?? $thread->id)->all();

        return array_values(array_diff($resting->pluck('id')->all(), $askingIds));
    }

    /**
     * Leaves out the threads whose close is queued and still alive: the person who closed one is done with it, so it
     * leaves the open list at once while its sandbox stops in the background. It comes back when the close fails or
     * goes stale.
     *
     * @param  Builder<Thread>  $query
     * @return Builder<Thread>
     */
    public static function withoutClosing(Builder $query): Builder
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
                'plan_part_name' => self::planPartName(),
            ])
            ->orderBy('id');
    }

    /**
     * The name of a sub-thread's plan part, which `Thread::shortName()` reads.
     *
     * @return Builder<ThreadPlanPart>
     */
    private static function planPartName(): Builder
    {
        return ThreadPlanPart::query()->select('name')->whereColumn('child_thread_id', 'threads.id')->limit(1);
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
            ->push($root->owner_user_id)
            ->merge(Thread::query()->withoutGlobalScopes()->where('parent_thread_id', $root->id)->whereNotNull('brief_by_user_id')->pluck('brief_by_user_id'))
            ->reject(fn (mixed $id): bool => $root->isHandedOnBy((int) $id))
            ->merge(CoOwnerRequest::query()
                ->whereIn('task_id', YakTask::query()->withoutGlobalScopes()->where('thread_id', $root->id)->select('id'))
                ->where('status', CoOwnerRequestStatus::Pending)
                ->pluck('asked_user_ids')->flatten());

        return array_values($ids->filter()->map(fn (mixed $id): int => (int) $id)->unique()->all());
    }

    /**
     * @param  Builder<Thread>  $query
     * @return Builder<Thread>
     */
    private static function mine(Builder $query, User $user): Builder
    {
        $takesPart = function (Builder $query) use ($user): void {
            $query->where('created_by_user_id', $user->id)
                // The owner may not be the person who started the thread: somebody claims a thread that Yak started. A
                // sub-thread copies the owner of its main thread, but it asks the person who wrote its brief.
                ->orWhere(fn (Builder $owned) => $owned->where('owner_user_id', $user->id)->whereNull('parent_thread_id'))
                ->orWhereHas('runs', fn (Builder $runs) => $runs->where('driver_user_id', $user->id))
                ->orWhereHas('tasks', fn (Builder $tasks) => $tasks->where('started_by_user_id', $user->id))
                // A sub-thread asks the person who wrote its brief anew, also in the thread of somebody else.
                ->orWhereHas('children', fn (Builder $children) => $children->withoutGlobalScopes()->where('brief_by_user_id', $user->id));
        };

        return $query->where(fn (Builder $query) => $query
            // Who handed the thread to somebody else did their part; the same rule as Thread::isHandedOnBy().
            ->where(fn (Builder $query) => $query->where($takesPart)->whereNotExists(fn ($handedOn) => $handedOn
                ->selectRaw('1')
                ->from('threads as owner_root')
                ->whereRaw('owner_root.id = coalesce(threads.root_thread_id, threads.id)')
                ->where('owner_root.owner_user_id', '!=', $user->id)
                ->whereJsonContains('owner_root.former_owner_ids', $user->id)))
            ->orWhereHas('tasks', fn (Builder $tasks) => $tasks->whereIn('tasks.id', CoOwnerRequest::query()
                ->select('task_id')
                ->where('status', CoOwnerRequestStatus::Pending)
                ->whereJsonContains('asked_user_ids', $user->id))));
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
        $isUnread = $thread->isOpen() && self::isUnread($run, $seen->get($thread->id), $thread->standInFor($thread->created_by_user_id) === $viewer->id);
        $status = self::status($thread, $run)->value;

        return [
            'id' => $thread->public_id,
            'title' => Str::limit($thread->title, 120),
            'repo' => self::repoLabel($thread),
            'workType' => self::workType($thread),
            'step' => $thread->current_step ?? ($status === ThreadListStatus::Running->value ? collect($thread->steps)->firstWhere('state', 'active')['title'] ?? null : null),
            'status' => $status,
            'repoWork' => self::repoWork($thread, $status, $children),
            'hasNoOwner' => $thread->owner_user_id === null && $thread->created_by_user_id === null,
            'isQueued' => $thread->isOpen() && self::isQueued($thread),
            'needsYouReason' => $reason?->value,
            'needsYouLabel' => $label,
            'needsYouDetail' => self::needsYouDetail($thread, $label, $wait, $run),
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
            'newReplyAt' => $isUnread && $run !== null ? ($run->finished_at ?? $run->updated_at) : null,
            'lastTurnState' => $run?->turn_state,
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
     * @param  array<int, ReviewWorkState>  $reviewWork  what is left of the review, by id of the pull request row
     * @param  list<ThreadState>  $childStates
     * @param  array<string, FeedbackWait>  $feedback  who waits for an answer, by address of the pull request
     * @return array<string, mixed>
     */
    private static function withViewerState(array $row, Thread $thread, User $viewer, bool $isOwner, array $waits, array $reviewWork, array $childStates, CarbonInterface $now, bool $isBackFromSnooze = false, array $feedback = []): array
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

        $family = collect([$thread])->concat($thread->parent_thread_id === null && $thread->relationLoaded('children') ? $thread->children : []);
        $familyRows = [$row, ...($row['children'] ?? [])];
        $newReplyAt = collect($familyRows)->max('newReplyAt');
        $lastMergedAt = $pullRequestRows->where('pull_request_state', 'merged')->max('pull_request_closed_at');
        // Only the owner may publish the held work of a private family.
        $isAskedToPublish = $thread->owner_user_id === $viewer->id
            && $family->contains(fn (Thread $member): bool => $member->unpushed_commits_error === ThreadPublishGuard::HELD_MESSAGE && $member->publish_acknowledged_at === null)
            && ThreadPublishGuard::waitsForOwner($thread);

        // Only the row of a sub-thread has a board state, which also knows the work that goes on without a turn.
        $boardState = $row['state'] ?? null;
        // A stopped stack keeps the mark of what a sub-thread waited for, but nothing starts it any more.
        $isUnderWay = $boardState !== 'stopped';

        $computer = $thread->owner_side === ThreadOwnerSide::Device ? $thread->ownerDevice : null;
        $isOnOwnComputer = $computer !== null && $computer->user_id === $viewer->id;

        // The first job of a thread makes the sandbox and the branch ready, and only then writes the first turn.
        $head = $thread->tasks->last();
        $isBeforeFirstTurn = $row['lastTurnState'] === null && $thread->blocked_reason === null && $head?->dispatched_at !== null && in_array($head->status, ThreadRequestStatus::TURN_TASK_STATUSES, true);

        $feedbackWait = $pullRequestRows->map(fn (ThreadRepository $repository): ?array => $feedback[(string) $repository->pull_request_url] ?? null)->filter()->first();

        $decision = ThreadStateRule::decide([
            'isOpen' => $thread->isOpen(),
            'closedAt' => $thread->closed_at,
            'isClosedByPullRequests' => $thread->close_reason === 'pr_merged',
            'needsYouLabel' => $row['needsYouReason'] === null ? null : (is_string($row['needsYouLabel']) ? $row['needsYouLabel'] : 'Needs you'),
            'isWorking' => $isUnderWay && (in_array($row['status'], [ThreadListStatus::Running->value, ThreadListStatus::WaitingForRepository->value], true)
                || $boardState === 'working'
                || ($boardState === 'starting' && $thread->start_requested_at !== null)
                || $isBeforeFirstTurn),
            'isQueued' => $isUnderWay && (($row['isQueued'] ?? false) || ($boardState === 'waiting' && $row['stackState'] === 'queued' && $thread->blocked_reason === null)),
            // The work is pushed, and its pull request opens only after the checks.
            'isAwaitingChecks' => $boardState === 'checks' && $pullRequests === [],
            // Neither card gives the row a line. A paused queue waits for a decision, or for somebody to resume it.
            'hasOpenCard' => $isAskedToPublish || $family->contains(fn (Thread $member): bool => $member->queue_paused_reason !== null),
            // What failed, is blocked or is on a computer is unfinished for everybody, not only for the person who has to act.
            // A sub-thread that is blocked is `failed` on the board.
            'hasUnfinishedWork' => ($boardState === null && ($row['isFailed'] || $row['status'] === ThreadListStatus::Blocked->value))
                || in_array('failed', array_column($familyRows, 'state'), true)
                || in_array(TurnState::StoppedByGuard, array_column($familyRows, 'lastTurnState'), true)
                || $family->contains(fn (Thread $member): bool => $member->unpushed_commits_error !== null || $member->owner_side === ThreadOwnerSide::Device)
                || $pullRequestRows->contains(fn (ThreadRepository $repository): bool => $repository->hasPushWithoutPullRequest()),
            // Who merged knew every reply before the merge. A snooze that ended reminds the viewer until they open the thread.
            'hasNewReply' => $isBackFromSnooze || ($newReplyAt !== null && ($lastMergedAt === null || $newReplyAt->greaterThan($lastMergedAt))),
            'remainingWork' => $thread->remaining_work,
            'unfinishedLine' => match (true) {
                $row['lastTurnState'] === TurnState::Interrupted => 'Stopped',
                $row['lastTurnState'] === TurnState::StoppedByGuard => 'Paused after a long run',
                $thread->unpushed_commits_error !== null => 'Not on GitHub yet',
                default => null,
            },
            'isRecordingWalkthrough' => $thread->getAttribute('is_recording_walkthrough') === true,
            'isFixingConflicts' => $pullRequestRows->contains(fn (ThreadRepository $repository): bool => ConflictFixes::isActive($repository)),
            // Only its owner reads the name of a computer.
            'computerLine' => match (true) {
                $computer === null => null,
                $isOnOwnComputer => "On {$computer->name}",
                default => 'On ' . Str::before((string) $computer->user?->name, ' ') . '’s computer',
            },
            'isOnOwnComputer' => $isOnOwnComputer,
            'isOwner' => $isOwner,
            // A thread that nobody started has an owner once somebody claimed it. A sub-thread only copies that owner.
            'ownerName' => ($thread->isHandedOnBy($thread->created_by_user_id) ? $thread->owner : $thread->creator ?? ($thread->isChild() ? null : $thread->owner))?->name,
            'waitForOthersText' => $wait !== null && ! $wait['isForViewer'] ? $wait['text'] : null,
            'feedbackLine' => $feedbackWait['line'] ?? null,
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
            // Whose picture stands beside the line; only on a row whose line is about a person.
            ...($feedbackWait !== null && $decision['subline'] === $feedbackWait['line'] ? ['statePerson' => ['name' => $feedbackWait['person']['name'], 'avatarUrl' => $feedbackWait['person']['avatarUrl']]] : []),
        ];
    }

    /**
     * What the state rule needs to know about one pull request, as the viewer sees it.
     *
     * @param  ReviewWorkState|null  $reviewWork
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
            'hasOpenReviewFindings' => $reviewWork === 'left_open',
            'isReviewedByViewer' => $isApprovedOnHead || $isMarkedOnHead,
            'isReviewRequestedFromViewer' => $login !== null && in_array($login, $requested, true),
            'hasChangesRequested' => collect($reviews)->contains(fn (array $review): bool => $review['state'] === 'changes_requested'),
            // The viewer's own review is a fact of its own, so nobody waits for themselves.
            'requestedReviewers' => array_values(array_diff($requested, [$login])),
        ];
    }

    /**
     * What a person started the thread for; null for a sub-thread, whose main thread says it, and for setup and reviews.
     *
     * @return 'change'|'research'|'idea'|null
     */
    private static function workType(Thread $thread): ?string
    {
        if ($thread->isChild()) {
            return null;
        }

        // An idea has a task in fix mode, so its flag comes first.
        return $thread->is_idea ? 'idea' : match ($thread->tasks->first()?->mode) {
            TaskMode::Research => 'research',
            TaskMode::Fix, null => 'change',
            TaskMode::Setup, TaskMode::Review, TaskMode::ReviewCases, TaskMode::ReviewVideo => null,
        };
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

        $isOwnedByViewer = ($thread->owner_user_id ?? $thread->created_by_user_id ?? $thread->effectiveOwnerUserId()) === $viewer->id;

        // What stopped Yak does not stop the computer that has the thread now.
        if ($thread->owner_side === ThreadOwnerSide::Device) {
            return $ownWait;
        }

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
                $isTokenProblem => self::TOKEN_LABEL,
                $couldNotStart => SubThreadState::COULD_NOT_START,
                default => self::BLOCKED_LABEL,
            }];
        }

        return $ownWait;
    }

    /**
     * What the label leaves out, in one line of plain text: the error, the words of the question, or what blocks the thread.
     *
     * @param  ?Wait  $wait
     */
    private static function needsYouDetail(Thread $thread, ?string $label, ?array $wait, ?TaskRun $run): ?string
    {
        return match (true) {
            $label === self::FAILED_LABEL => match (true) {
                WalkthroughTurn::hasFailedChecks($run) => WalkthroughTurn::CHECKS_FAILED_DETAIL,
                $thread->tasks->last()?->status === TaskStatus::Failed => Str::limit(self::failureText($thread->tasks->last()), 200),
                default => Str::limit((string) $run?->getAttribute('failure_summary'), 200),
            },
            $label === self::BLOCKED_LABEL => match ($thread->blocked_reason) {
                ThreadBlockReason::UsageLimit => 'Usage limit reached',
                ThreadBlockReason::CredentialExposure => 'A credential was exposed',
                ThreadBlockReason::RestoreFailed => 'Rebuilding the sandbox stopped',
                ThreadBlockReason::ServerUnreachable => 'The server of the sandbox does not answer',
                ThreadBlockReason::RepositoryBecamePublic => 'The repository is public now',
                default => null,
            },
            $label !== null && $label === ($wait['label'] ?? null) => Markdown::toPlainText($wait['questionText'], 200) ?: null,
            default => null,
        };
    }

    /** The error of a failed task. The raw words of an API error say nothing to a person, so the reason stands in for them. */
    private static function failureText(YakTask $task): string
    {
        $error = (string) $task->error_log;

        return str_starts_with($error, 'API Error') && $task->stop_summary !== null ? $task->stop_summary : $error;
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
            // A snoozed thread has a place of its own, so it never stands for the others. An idea only passes on what its build says.
            if ($row['isFailed'] === true && ! isset($row['snoozedUntil']) && ! isset($row['builds'])) {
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
