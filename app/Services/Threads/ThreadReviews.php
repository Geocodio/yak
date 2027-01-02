<?php

namespace App\Services\Threads;

use App\Enums\RepositoryRole;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Models\PrReview;
use App\Models\PrReviewFinding;
use App\Models\PrReviewSkip;
use App\Models\PrTeammateReview;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\YakCommenterAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What a thread knows about the reviews of its pull requests, one row per pull request: Yak's review state, its open
 * findings, the quick or careful tier, and what each teammate said. Built from the database alone, so a page render
 * never waits on GitHub; webhooks and jobs keep the tables current.
 *
 * Yak states: `off` (reviews are off for the repository), `skipped`, `none`, `queued`, `reviewing`, `deep_running`,
 * `deep_held`, `reviewed`, `stale` (new commits since the review), `failed`, `deep_failed` (the fast review stands).
 *
 * @phpstan-type Reason array{code: string, text: string}
 * `tier.level` is `quick` or `careful`; a teammate's `state` is `approved`, `changes_requested`, `commented` or `requested`.
 * @phpstan-type ReviewRow array{
 *     pullRequest: array{number: int, repo: string, url: string, headSha: ?string},
 *     threadId: int,
 *     isPrimary: bool,
 *     state: string,
 *     skip: ?array{code: string, reason: string},
 *     round: int,
 *     scope: ?string,
 *     reviewedSha: ?string,
 *     isBehindHead: bool,
 *     verdict: ?string,
 *     counts: array{mustFix: int, shouldFix: int, questions: int, nits: int},
 *     findings: array{open: int, addressed: int, total: int, notPosted: int},
 *     deep: ?array{state: string, heldUntil: ?string, percent: ?int},
 *     failure: ?array{kind: string, resetsAt: ?string, message: ?string},
 *     tier: ?array{level: string, reasons: list<Reason>},
 *     teammates: list<array{login: string, state: string, openThreads: int}>,
 * }
 */
class ThreadReviews
{
    public function __construct(private readonly YakCommenterAccess $access) {}

    /**
     * One row per pull request the thread and its sub-threads hold, in the order of their repository rows, or only the
     * rows of the pull requests with this number.
     *
     * @return list<ReviewRow>
     */
    public function forThread(Thread $thread, ?int $number = null): array
    {
        // A plain id list, not `OR IN (subquery)`, so MariaDB reads the thread_id index.
        $holderIds = [$thread->id, ...Thread::query()->withoutGlobalScopes()->where('parent_thread_id', $thread->id)->pluck('id')->all()];
        $rows = ThreadRepository::query()
            ->whereIn('thread_id', $holderIds)
            ->whereNotNull('pull_request_url')
            ->where('role', '!=', RepositoryRole::Context->value)
            ->when($number !== null, fn (Builder $rows) => $rows->where('pull_request_number', $number))
            ->orderBy('id')
            ->get()
            ->unique('pull_request_url')
            ->values();

        if ($rows->isEmpty()) {
            return [];
        }

        $isGuest = $this->access->isGuestThread($thread);
        $urls = array_values(array_map(fn (ThreadRepository $row): string => (string) $row->pull_request_url, $rows->all()));
        $owners = $isGuest ? [] : $this->ownerRootThreads($urls);
        $rootId = $thread->rootThread()->id;

        return $this->build($rows, fn (ThreadRepository $row): bool => ! $isGuest && (! array_key_exists((string) $row->pull_request_url, $owners) || $owners[(string) $row->pull_request_url] === $rootId));
    }

    /**
     * One row per given pull request row, read in a few queries for a whole list. Which thread owns each pull request
     * is not looked at: every row reads as primary.
     *
     * @param  Collection<int, ThreadRepository>  $rows  rows with a pull request, one per pull request URL
     * @return list<ReviewRow>
     */
    public function forPullRequestRows(Collection $rows): array
    {
        return $rows->isEmpty() ? [] : $this->build($rows->values(), fn (ThreadRepository $row): bool => true);
    }

    /**
     * The row of one pull request of the thread, or null when the thread holds no such pull request. Pull request
     * numbers repeat across repositories, so `$repo` picks one when given.
     *
     * @return ReviewRow|null
     */
    public function rowFor(Thread $thread, int $number, ?string $repo = null): ?array
    {
        foreach ($this->forThread($thread, $number) as $row) {
            if ($row['pullRequest']['number'] === $number && ($repo === null || $row['pullRequest']['repo'] === $repo)) {
                return $row;
            }
        }

        return null;
    }

    /**
     * The findings of a pull request that nobody has settled, oldest first: the same set the row counts as open.
     *
     * @return Collection<int, PrReviewFinding>
     */
    public function openFindings(string $prUrl): Collection
    {
        return $this->findingsThatCount($prUrl)->filter(fn (PrReviewFinding $finding): bool => $finding->isOpen())->values();
    }

    /**
     * The findings that count for a pull request, settled ones too, oldest first: what the Review tab lists.
     *
     * @return Collection<int, PrReviewFinding>
     */
    public function findingsThatCount(string $prUrl): Collection
    {
        return $this->findingsThatCountOfEach([$prUrl])[$prUrl];
    }

    /**
     * {@see findingsThatCount()} of several pull requests, read with the same few queries as one.
     *
     * @param  list<string>  $prUrls
     * @return array<string, Collection<int, PrReviewFinding>> by pull request URL
     */
    public function findingsThatCountOfEach(array $prUrls): array
    {
        $reviews = PrReview::query()->withoutGlobalScopes()->whereIn('pr_url', $prUrls)->orderBy('id')->get()->groupBy('pr_url');
        $findings = PrReviewFinding::query()->whereIn('pr_url', $prUrls)->orderBy('id')->get()->groupBy('pr_url');
        $live = [];

        foreach ($prUrls as $prUrl) {
            $live[$prUrl] = self::liveFindings($reviews->get($prUrl, new Collection), $findings->get($prUrl, new Collection))->values();
        }

        return $live;
    }

    /**
     * The findings that count for a pull request. A review of new commits adds to what the reviews before it found; a
     * review of the whole pull request replaces it, apart from the findings it carried forward (they hold a status).
     *
     * @param  Collection<int, PrReview>  $reviews  oldest first
     * @param  Collection<int, PrReviewFinding>  $findings
     * @return Collection<int, PrReviewFinding>
     */
    public static function liveFindings(Collection $reviews, Collection $findings): Collection
    {
        $current = $reviews->whereNull('dismissed_at')->last();
        $whole = $reviews->where('id', '<=', $current->id ?? 0)->where('review_scope', 'full')->last();

        return $findings->filter(fn (PrReviewFinding $finding): bool => $current !== null && $finding->pr_review_id <= $current->id
            && ($finding->resolution_status !== null || $finding->pr_review_id >= ($whole->id ?? $current->id)));
    }

    /**
     * @param  Collection<int, ThreadRepository>  $rows
     * @param  callable(ThreadRepository): bool  $isPrimary
     * @return list<ReviewRow>
     */
    private function build(Collection $rows, callable $isPrimary): array
    {
        $urls = array_values(array_map(fn (ThreadRepository $row): string => (string) $row->pull_request_url, $rows->all()));
        $reviews = PrReview::query()->withoutGlobalScopes()->whereIn('pr_url', $urls)->orderBy('id')->get()->groupBy('pr_url');
        // Only the columns a row reads: the sidebar builds rows for every open pull request.
        $tasks = YakTask::query()->withoutGlobalScopes()->where('mode', TaskMode::Review)->whereIn('pr_url', $urls)->orderByDesc('id')
            ->get(['id', 'pr_url', 'status', 'failure_kind', 'resets_at', 'stop_summary', 'error_log', 'created_at'])->groupBy('pr_url');
        $findings = PrReviewFinding::query()->whereIn('pr_url', $urls)
            ->get(['id', 'pr_url', 'pr_review_id', 'severity', 'is_question', 'resolution_status', 'placement'])->groupBy('pr_url');
        $skips = PrReviewSkip::query()->whereIn('pr_url', $urls)->get()->keyBy('pr_url');
        $openThreads = PrTeammateReviewThread::query()->whereIn('pr_url', $urls)->where('is_resolved', false)->get()->groupBy('pr_url');
        $teammateReviews = PrTeammateReview::query()->whereIn('pr_url', $urls)->orderBy('id')->get()->groupBy('pr_url');
        $repositories = Repository::query()->with('configFiles')->whereIn('slug', $rows->pluck('repo')->unique()->all())->get()->keyBy('slug');

        return array_values($rows->map(fn (ThreadRepository $row): array => $this->row(
            $row,
            $isPrimary($row),
            $repositories->get($row->repo),
            $reviews->get($row->pull_request_url, new Collection),
            $tasks->get($row->pull_request_url, new Collection)->first(),
            $findings->get($row->pull_request_url, new Collection),
            $skips->get($row->pull_request_url),
            $openThreads->get($row->pull_request_url, new Collection),
            $teammateReviews->get($row->pull_request_url, new Collection),
        ))->all());
    }

    /**
     * @param  bool  $isPrimary  whether the thread asked about owns the pull request
     * @param  Collection<int, PrReview>  $reviews  every review of the pull request, oldest first
     * @param  Collection<int, PrReviewFinding>  $findings  of every round; the ones that count are the latest round's and the earlier ones it carried forward (they hold a status)
     * @param  Collection<int, PrTeammateReviewThread>  $openThreads
     * @param  Collection<int, PrTeammateReview>  $teammateReviews
     * @return ReviewRow
     */
    private function row(ThreadRepository $row, bool $isPrimary, ?Repository $repository, Collection $reviews, ?YakTask $latestTask, Collection $findings, ?PrReviewSkip $skip, Collection $openThreads, Collection $teammateReviews): array
    {
        $head = $row->pull_request_head_sha;
        $current = $reviews->whereNull('dismissed_at')->last();
        $round = $current === null ? 0 : $reviews->where('id', '<=', $current->id)->count();
        $reviewedSha = $current?->commit_sha_reviewed;
        $isBehindHead = $current !== null && $head !== null && ! $current->covers($head);

        $liveFindings = self::liveFindings($reviews, $findings);
        $open = $liveFindings->filter(fn (PrReviewFinding $finding): bool => $finding->isOpen());
        $teammates = $this->teammates($row, $openThreads, $teammateReviews);
        $hasChangesRequested = collect($teammates)->contains(fn (array $teammate): bool => $teammate['state'] === 'changes_requested');
        $task = $latestTask !== null && ($current === null || $latestTask->id >= $current->yak_task_id) ? $latestTask : null;
        $reviewedAt = $current === null ? null : ($current->submitted_at ?? $current->created_at);
        $skipIsCurrent = $skip !== null
            && ($reviewedAt === null || $skip->skipped_at->greaterThan($reviewedAt))
            && ($task?->created_at === null || $skip->skipped_at->greaterThan($task->created_at));

        [$state, $failure] = $this->state($repository, $current, $task, $skipIsCurrent, $isBehindHead);

        return [
            'pullRequest' => [
                'number' => (int) $row->pull_request_number,
                'repo' => $row->repo,
                'url' => (string) $row->pull_request_url,
                'headSha' => $head,
            ],
            'threadId' => $row->thread_id,
            'isPrimary' => $isPrimary,
            'state' => $state,
            'skip' => $state === 'skipped' && $skip !== null ? ['code' => $skip->code, 'reason' => $skip->reason] : null,
            'round' => $round,
            'scope' => $current?->review_scope,
            'reviewedSha' => $reviewedSha,
            'isBehindHead' => $isBehindHead,
            'verdict' => $current?->verdict,
            'counts' => [
                'mustFix' => $open->filter(fn (PrReviewFinding $finding): bool => ! $finding->is_question && $finding->severity === 'must_fix')->count(),
                'shouldFix' => $open->filter(fn (PrReviewFinding $finding): bool => ! $finding->is_question && $finding->severity === 'should_fix')->count(),
                'questions' => $open->filter(fn (PrReviewFinding $finding): bool => $finding->is_question)->count(),
                'nits' => $open->filter(fn (PrReviewFinding $finding): bool => ! $finding->is_question && $finding->severity === 'consider')->count(),
            ],
            'findings' => [
                'open' => $open->count(),
                'addressed' => $liveFindings->count() - $open->count(),
                'total' => $liveFindings->count(),
                'notPosted' => $open->where('placement', PrReviewFinding::PLACEMENT_CAPPED)->count(),
            ],
            'deep' => $current === null ? null : $this->deep($current),
            'failure' => $failure,
            'tier' => $this->tier($reviews, $findings, $hasChangesRequested),
            'teammates' => $teammates,
        ];
    }

    /**
     * The state of the pull request and, for a failed one, why.
     *
     * @return array{0: string, 1: ?array{kind: string, resetsAt: ?string, message: ?string}}
     */
    private function state(?Repository $repository, ?PrReview $current, ?YakTask $task, bool $skipIsCurrent, bool $isBehindHead): array
    {
        $hasOwnRow = $task !== null && $current !== null && $task->id === $current->yak_task_id;

        if ($task !== null && ! $hasOwnRow) {
            if (in_array($task->status, [TaskStatus::Pending, TaskStatus::Retrying], true)) {
                return ['queued', null];
            }

            if ($task->status === TaskStatus::Running) {
                return ['reviewing', null];
            }

            if ($task->status === TaskStatus::Failed) {
                return ['failed', [
                    'kind' => $task->failure_kind->value ?? 'other',
                    'resetsAt' => $task->resets_at?->toIso8601String(),
                    'message' => $task->stop_summary ?? $task->error_log,
                ]];
            }
        }

        if ($current !== null) {
            $deepStatus = $current->deep_review['status'] ?? null;

            // A deep review still marked running whose task died never finishes.
            if ($deepStatus === 'running' && $hasOwnRow && in_array($task->status, [TaskStatus::Failed, TaskStatus::Expired], true)) {
                return ['deep_failed', [
                    'kind' => $task->failure_kind->value ?? 'other',
                    'resetsAt' => $task->resets_at?->toIso8601String(),
                    'message' => $task->stop_summary ?? $task->error_log,
                ]];
            }

            if (in_array($deepStatus, ['pending', 'running'], true)) {
                return [isset($current->deep_review['held']) ? 'deep_held' : 'deep_running', null];
            }

            if ($isBehindHead) {
                return ['stale', null];
            }

            if ($deepStatus === 'failed') {
                return ['deep_failed', [
                    'kind' => (string) ($current->deep_review['failure_kind'] ?? 'other'),
                    'resetsAt' => $current->deep_review['resets_at'] ?? null,
                    'message' => $current->deep_review['failure'] ?? null,
                ]];
            }

            return ['reviewed', null];
        }

        return [match (true) {
            $repository !== null && ! $repository->storedSettings()->reviewEnabled() => 'off',
            $skipIsCurrent => 'skipped',
            default => 'none',
        }, null];
    }

    /**
     * @return array{state: string, heldUntil: ?string, percent: ?int}|null
     */
    private function deep(PrReview $review): ?array
    {
        $deep = $review->deep_review;

        if ($deep === null || ! isset($deep['status'])) {
            return null;
        }

        $held = in_array($deep['status'], ['pending', 'running'], true) && is_array($deep['held'] ?? null) ? $deep['held'] : null;

        return [
            'state' => $held !== null ? 'held' : (string) $deep['status'],
            'heldUntil' => $held['until'] ?? null,
            'percent' => isset($held['percent']) ? (int) $held['percent'] : null,
        ];
    }

    /**
     * Quick when every round so far called for no deep review, raised no must-fix and judged the risk low, and no
     * teammate asks for changes. The tier only goes up: one careful round keeps the pull request careful. A review
     * stored before the risk was recorded has no risk key and is not read as unknown.
     *
     * @param  Collection<int, PrReview>  $reviews
     * @param  Collection<int, PrReviewFinding>  $findings
     * @return array{level: string, reasons: list<Reason>}|null
     */
    private function tier(Collection $reviews, Collection $findings, bool $hasChangesRequested): ?array
    {
        if ($reviews->isEmpty() && ! $hasChangesRequested) {
            return null;
        }

        $reasons = [];

        foreach ($reviews as $review) {
            $decision = $review->pipeline['decision'] ?? [];
            $needsDeep = $review->deep_review !== null
                || ($decision['ran'] ?? false) === true
                || ($decision['skip'] ?? null) === 'planner_failed';
            $hasRisk = array_key_exists('risk', $review->risk_assessment ?? []);
            $risk = $review->risk_assessment['risk'] ?? null;
            $hasMustFix = $findings->contains(fn (PrReviewFinding $finding): bool => $finding->pr_review_id === $review->id
                && ! $finding->is_question
                && $finding->severity === 'must_fix'
                && $finding->resolution_status !== 'withdrawn');

            if ($needsDeep) {
                $reasons['deep_review'] = 'A deep check was called for.';
            }

            if ($hasMustFix) {
                $reasons['must_fix'] = 'A check raised a must-fix finding.';
            }

            if ($risk === 'high') {
                $reasons['high_risk'] = 'The change is high risk.';
            } elseif ($hasRisk && $risk !== 'low') {
                $reasons['unknown_risk'] = 'Yak could not tell how risky the change is.';
            }
        }

        if ($hasChangesRequested) {
            $reasons['changes_requested'] = 'A teammate asked for changes.';
        }

        return [
            'level' => $reasons === [] ? 'quick' : 'careful',
            'reasons' => array_map(fn (string $code, string $text): array => ['code' => $code, 'text' => $text], array_keys($reasons), array_values($reasons)),
        ];
    }

    /**
     * Each person's latest verdict on the pull request, the people asked to review who have not, and how many of
     * their review threads are still open.
     *
     * @param  Collection<int, PrTeammateReviewThread>  $openThreads
     * @param  Collection<int, PrTeammateReview>  $teammateReviews
     * @return list<array{login: string, state: string, openThreads: int}>
     */
    private function teammates(ThreadRepository $row, Collection $openThreads, Collection $teammateReviews): array
    {
        $states = [];

        foreach ($teammateReviews as $review) {
            if (in_array($review->state, ['approved', 'changes_requested', 'commented'], true)) {
                $login = strtolower($review->author_login);
                $existing = $states[$login] ?? null;
                $states[$login] = $existing !== null && $review->state === 'commented' && in_array($existing, ['approved', 'changes_requested'], true) ? $existing : $review->state;
            }
        }

        foreach ($row->pull_request_reviews ?? [] as $login => $review) {
            if (in_array($review['state'], ['approved', 'changes_requested', 'commented'], true)) {
                $states[strtolower((string) $login)] = $review['state'];
            } else {
                unset($states[strtolower((string) $login)]);
            }
        }

        $threadsBy = $openThreads->countBy(fn (PrTeammateReviewThread $thread): string => strtolower($thread->author_login));

        foreach ($threadsBy->keys() as $login) {
            $states[$login] ??= 'commented';
        }

        foreach ($row->pull_request_requested_reviewers ?? [] as $login) {
            $states[strtolower($login)] ??= 'requested';
        }

        $teammates = [];

        foreach ($states as $login => $state) {
            $teammates[] = ['login' => (string) $login, 'state' => $state, 'openThreads' => (int) ($threadsBy[$login] ?? 0)];
        }

        usort($teammates, fn (array $a, array $b): int => strcmp($a['login'], $b['login']));

        return $teammates;
    }

    /**
     * The root thread that owns each pull request that has an owner, read the way a follow-up finds the owner of a
     * pull request: a thread a person started from the pull request first, then the first conversation that worked on
     * it. Where no task says so, the first open thread that holds it owns it, so two threads never both do. A guest
     * thread, one a summon opened on someone else's pull request, never owns it.
     *
     * @param  list<string>  $urls
     * @return array<string, int> pull request URL => id of the owning root thread
     */
    public function ownerRootThreads(array $urls): array
    {
        $tasks = YakTask::query()->withoutGlobalScopes()
            ->whereIn('pr_url', $urls)
            ->whereNotIn('mode', [TaskMode::Review, TaskMode::Research])
            ->whereNotNull('thread_id')
            ->orderBy('id')
            ->get(['id', 'pr_url', 'thread_id', 'parent_task_id', 'targets_external_pr'])
            ->groupBy('pr_url');
        $threads = Thread::query()->withoutGlobalScopes()
            ->whereIn('id', $tasks->flatten()->pluck('thread_id')->unique()->all())
            ->get(['id', 'root_thread_id', 'started_from_pull_request'])
            ->keyBy('id');

        $owners = [];

        foreach ($tasks as $url => $candidates) {
            $roots = $candidates->whereNull('parent_task_id');
            $owner = $roots->filter(fn (YakTask $task): bool => $threads->get($task->thread_id)?->started_from_pull_request !== null)->last()
                ?? $roots->first()
                ?? $candidates->first();

            if ($owner === null || $owner->targets_external_pr) {
                continue;
            }

            $thread = $threads->get($owner->thread_id);
            $rootId = $thread === null ? $owner->thread_id : ($thread->root_thread_id ?? $thread->id);

            if ($rootId !== null) {
                $owners[(string) $url] = $rootId;
            }
        }

        return $owners + $this->firstHolders(array_values(array_diff($urls, array_keys($owners))));
    }

    /**
     * The root of the first open thread that holds each open pull request, for the ones that several threads hold.
     *
     * @param  list<string>  $urls
     * @return array<string, int> pull request URL => id of the root thread
     */
    private function firstHolders(array $urls): array
    {
        if ($urls === []) {
            return [];
        }

        $shared = ThreadRepository::query()->whereIn('pull_request_url', $urls)
            ->where('role', '!=', RepositoryRole::Context->value)->where('pull_request_state', 'open')
            ->orderBy('id')->get(['id', 'thread_id', 'pull_request_url'])
            ->groupBy('pull_request_url')->filter(fn (Collection $rows): bool => $rows->count() > 1);

        if ($shared->isEmpty()) {
            return [];
        }

        $threads = Thread::query()->withoutGlobalScopes()->whereIn('id', $shared->flatten()->pluck('thread_id')->unique()->all())->get()->keyBy('id');
        $rootOf = fn (Thread $thread): int => $thread->root_thread_id ?? $thread->id;
        $guests = YakTask::query()->withoutGlobalScopes()->whereIn('thread_id', $threads->map($rootOf)->unique()->values()->all())
            ->whereNull('parent_task_id')->where('targets_external_pr', true)->pluck('thread_id')->all();
        $holders = [];

        foreach ($shared as $url => $rows) {
            $first = $rows->map(fn (ThreadRepository $row): ?Thread => $threads->get($row->thread_id))->filter()
                ->reject(fn (Thread $thread): bool => in_array($rootOf($thread), $guests, true))
                ->sortBy(fn (Thread $thread): int => $thread->isOpen() ? 0 : 1)->first();

            if ($first !== null) {
                $holders[(string) $url] = $rootOf($first);
            }
        }

        return $holders;
    }
}
