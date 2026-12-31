<?php

namespace App\Services\Threads\PullRequests;

use App\Channels\GitHub\AppService;
use App\Http\Controllers\Settings\GitHubAccountController;
use App\Http\Resources\ActionRunData;
use App\Http\Resources\ArmedMergeData;
use App\Http\Resources\ReviewStatusData;
use App\Jobs\Threads\ChangePullRequestJob;
use App\Jobs\Threads\MergeAllPullRequestsJob;
use App\Jobs\Threads\MergePullRequestJob;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadDiffRepository;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Repositories\RepositoryRemoteReads;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadFamilyWork;
use App\Services\Threads\ThreadReviews;
use App\Support\Markdown;
use App\Support\ReviewWording;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The read model of the Pull requests panel. The array shape below is the
 * source of truth for `resources/js/types/thread-pull-requests.ts`.
 *
 * `actionRuns` holds the latest run (finished within 30 minutes, or pending) of each pull request action, started by
 * the routes `threads.pull-requests.{merge,draft,ready,update-branch,request-review}`; `mergeAllRun` the one of
 * `threads.pull-requests.merge-all`. Their `result` shapes are documented on the jobs that write them.
 *
 * @phpstan-type MergeFacts array{branch: ?string, isDraft: bool, headSha: ?string, mergeableState: ?string, hasConflicts: bool, requiredChecks: ?array{passed: int, total: int}, optionalFailures: list<string>, yakReview: array{status: 'running'|'none'}, reviewStatus: ReviewStatus|null, approval: array{approvedBy: list<string>, changesRequestedBy: list<string>, requestedReviewers: list<string>, isReviewedByYou: bool, canMarkReviewed: bool, isOwn: bool, isAskedOfYou: bool, selfReview: 'current'|'older'|'none'}, merge: array{isMergeable: bool, position: ?int, methods: ?list<array{method: 'squash'|'merge'|'rebase', label: string, isAllowed: bool}>, defaultMethod: ?string, deletesBranchOnMerge: bool}, actionRuns: array<'merge'|'draft'|'ready'|'update-branch'|'request-review', ActionRunShape>}
 *
 * @phpstan-import-type ArmedMergeShape from ArmedMergeData
 * @phpstan-import-type ReviewStatus from ReviewStatusData
 * @phpstan-import-type MergeAllShape from MergeAllPlan
 *
 * @phpstan-type ActionRunShape array{id: int, kind: string, status: 'pending'|'done'|'failed', message: ?string, result: array<string, mixed>|null, startedAt: string, finishedAt: ?string, startedBy: ?array{name: string, isYou: bool}}
 */
class ThreadPullRequestsPanel
{
    public function __construct(
        private readonly MergeOrder $mergeOrder,
        private readonly SiblingBlock $siblingBlock,
        private readonly ThreadAccess $access,
        private readonly AppService $github,
        private readonly ThreadReviews $reviews,
        private readonly MergeAllPlan $mergeAllPlan,
    ) {}

    /**
     * @return array{
     *     state: 'none'|'waiting_for_ci'|'blocked'|'no_answer'|'ready'|'partial'|'done',
     *     banner: array{title: string, body: string, tone: 'info'|'danger'|'success'},
     *     openCount: int,
     *     totalCount: int,
     *     canDrive: bool,
     *     hasGitHubToken: bool,
     *     connectGitHubUrl: string,
     *     reviewerOptions: list<array{login: string, name: string, avatarUrl: ?string}>,
     *     mergeAllRun: ?ActionRunShape,
     *     afterMerge: array{remainingWork: ?string, staysOpenBecause: ?string, otherOpenPullRequests: int},
     *     pullRequests: list<array{rowId: int, repo: string, repoInitials: string, role: string, number: ?int, url: string, title: string, titleHtml: string, state: 'open'|'merged'|'closed', closedAt: ?string, ci: ?array{status: string, passedChecks: int, totalChecks: int, checks: list<array{name: string, state: string, durationSeconds: ?int, excerpt: ?string}>}, hasUnansweredChecks: bool, mergeAfter: ?array{repo: string, number: ?int, reason: ?string}, siblingBlock: ?string, siblingBlockHtml: ?string, canAskToFix: bool, authorLogin: ?string, authorIsYak: bool, canConnectGitHub: bool, branch: ?string, isDraft: bool, headSha: ?string, mergeableState: ?string, hasConflicts: bool, requiredChecks: ?array{passed: int, total: int}, optionalFailures: list<string>, yakReview: array{status: 'running'|'none'}, reviewStatus: ReviewStatus|null, approval: array{approvedBy: list<string>, changesRequestedBy: list<string>, requestedReviewers: list<string>, isReviewedByYou: bool, canMarkReviewed: bool, isOwn: bool, isAskedOfYou: bool, selfReview: 'current'|'older'|'none'}, merge: array{isMergeable: bool, position: ?int, methods: ?list<array{method: 'squash'|'merge'|'rebase', label: string, isAllowed: bool}>, defaultMethod: ?string, deletesBranchOnMerge: bool}, actionRuns: array<'merge'|'draft'|'ready'|'update-branch'|'request-review', ActionRunShape>, mergeAll: MergeAllShape|null, armedMerge: ArmedMergeShape|null}>,
     *     withoutPullRequest: list<array{repo: string, role: string, reason: 'context'|'unchanged'|'pending', note: string}>,
     *     expectations: list<string>,
     * }
     */
    public function build(Thread $thread, ?User $viewer): array
    {
        $canDrive = $this->access->canDrive($viewer, $thread);
        $rows = $this->mergeOrder->forMenu($thread)->values();
        ThreadRepository::loadChecksSettings($rows);
        $openCount = $rows->filter(fn (ThreadRepository $row): bool => $row->hasOpenPullRequest())->count();
        $pullRequests = [];
        $previousOpen = null;
        $botLogin = $this->github->knownAppBotLogin();
        $repositories = Repository::query()->whereIn('slug', $rows->pluck('repo')->unique())->get()->keyBy('slug');
        $runs = $this->withStarters(ActionRunData::forKinds($thread, ['pull-request.*'], 30), $viewer);
        $reviews = array_column(array_map(fn (array $review): array => ['url' => $review['pullRequest']['url'], 'review' => $review], $this->reviews->forPullRequestRows($rows->filter(fn (ThreadRepository $row): bool => $row->hasOpenPullRequest() && $row->pull_request_url !== null)->unique('pull_request_url'))), 'review', 'url');
        $login = $viewer?->github_login === null ? null : strtolower($viewer->github_login);
        $openPosition = 0;
        $family = $rows->isEmpty() ? null : $this->mergeOrder->forStack($thread);
        $names = $this->siblingBlock->names([...$rows, ...$family ?? []]);
        $reviewStatuses = [];

        foreach ($rows->filter(fn (ThreadRepository $row): bool => $row->hasOpenPullRequest()) as $row) {
            $reviewStatuses[$row->id] = ReviewStatusData::for($row, $reviews[(string) $row->pull_request_url] ?? null);
        }

        $mergeAll = $this->mergeAllPlan->for($thread, $rows, array_map(fn (array $status): string => $status['key'], $reviewStatuses));
        $armedMerges = app(ArmedMerges::class)->openFor(array_values($rows->map(fn (ThreadRepository $row): int => $row->id)->all()));
        $isStarterWithoutToken = $viewer !== null && ! $thread->isOfAutomation() && $thread->rootThread()->created_by_user_id === $viewer->id && $viewer->github_access_token === null;

        foreach ($rows as $row) {
            $isOpen = $row->hasOpenPullRequest();
            $authorIsYak = $row->pull_request_author_login !== null && strcasecmp($row->pull_request_author_login, $botLogin) === 0;

            $pullRequests[] = [
                'rowId' => $row->id,
                'repo' => $names[$row->repo],
                'repoInitials' => self::initials($row->repo),
                'role' => $row->role->value,
                'number' => $row->pull_request_number,
                'url' => (string) $row->pull_request_url,
                'title' => (string) $row->pull_request_title,
                'titleHtml' => Markdown::titleToHtml($row->pull_request_title),
                'state' => $row->pull_request_state === 'merged' || $row->pull_request_state === 'closed' ? $row->pull_request_state : 'open',
                'closedAt' => $row->pull_request_closed_at?->toIso8601String(),
                'ci' => $this->ci($row),
                'hasUnansweredChecks' => $isOpen && $row->hasUnansweredChecks(),
                'mergeAfter' => $isOpen && $previousOpen !== null ? [
                    'repo' => $names[$previousOpen->repo],
                    'number' => $previousOpen->pull_request_number,
                    'reason' => $row->merge_reason,
                ] : null,
                'siblingBlock' => $siblingBlock = $this->siblingBlock->render($thread, $row, $family, $names),
                'siblingBlockHtml' => SiblingBlock::toPanelHtml($siblingBlock),
                'canAskToFix' => $canDrive && $isOpen && ($this->isFailing($row) || $row->pull_request_mergeable_state === 'dirty'),
                'authorLogin' => $row->pull_request_author_login,
                'authorIsYak' => $authorIsYak,
                'canConnectGitHub' => $authorIsYak && $isStarterWithoutToken,
                ...$this->mergeFacts($row, $thread, $viewer, $login, $repositories->get($row->repo), in_array($reviews[(string) $row->pull_request_url]['state'] ?? null, ['queued', 'reviewing', 'deep_running', 'deep_held'], true), $isOpen ? ++$openPosition : null, $runs, $reviewStatuses[$row->id] ?? null),
                'mergeAll' => $mergeAll[$row->id] ?? null,
                'armedMerge' => $isOpen && ($armed = $armedMerges->get($row->id)) !== null ? [...ArmedMergeData::for($armed), 'isOutside' => false] : null, // Here it sits on its own pull request, whoever asked.
            ];

            $previousOpen = $isOpen ? $row : $previousOpen;
        }

        $state = $this->state($rows->all(), $openCount);
        $failing = $rows->first(fn (ThreadRepository $row): bool => $row->hasOpenPullRequest() && $this->isFailing($row));

        return [
            'state' => $state,
            'banner' => $this->banner($state, $failing, $rows->count() - $openCount, $rows->count(), $rows->filter(fn (ThreadRepository $row): bool => $row->hasOpenPullRequest())->values()->all()),
            'openCount' => $openCount,
            'totalCount' => $rows->count(),
            'canDrive' => $canDrive,
            'hasGitHubToken' => $viewer?->github_access_token !== null,
            'connectGitHubUrl' => GitHubAccountController::connectUrl(route('threads.show', $thread, false)),
            'reviewerOptions' => $this->reviewerOptions($thread, $viewer),
            'mergeAllRun' => $runs[MergeAllPullRequestsJob::KIND] ?? null,
            'afterMerge' => $this->afterMerge($thread, $rows, $openCount),
            'pullRequests' => $pullRequests,
            'withoutPullRequest' => $this->withoutPullRequest($thread),
            'expectations' => $this->expectations($thread),
        ];
    }

    /**
     * What decides whether a merge closes the thread: what the agent says is still to do, and the work that holds the
     * thread open even after every pull request of this menu is merged. The open pull requests that merge in a sub-thread
     * of their own are counted apart: they hold the thread open however long the merge waits, other work can end first.
     *
     * @param  Collection<int, ThreadRepository>  $rows
     * @return array{remainingWork: ?string, staysOpenBecause: ?string, otherOpenPullRequests: int}
     */
    private function afterMerge(Thread $thread, Collection $rows, int $openCount): array
    {
        $urls = array_values($rows->map(fn (ThreadRepository $row): string => (string) $row->pull_request_url)->all());

        $familyWork = app(ThreadFamilyWork::class);
        $reason = $openCount === 0 ? null : $familyWork->reasonToStayOpen($thread, $urls);

        return [
            'remainingWork' => $thread->rootThread()->remaining_work,
            'staysOpenBecause' => $reason,
            'otherOpenPullRequests' => $reason === null ? 0 : $familyWork->openPullRequestCount($thread, $urls),
        ];
    }

    /**
     * The people of this install who can see the thread and have linked GitHub: who the viewer can ask for a review.
     * One query on Yak's own users; GitHub is not called. The menu leaves out each pull request's author.
     *
     * @return list<array{login: string, name: string, avatarUrl: ?string}>
     */
    private function reviewerOptions(Thread $thread, ?User $viewer): array
    {
        $people = $this->access->peopleWhoCanSee($thread)
            ->whereNotNull('github_login')
            ->when($viewer !== null, fn ($query) => $query->whereKeyNot($viewer?->id))
            ->orderBy('name')
            ->get(['id', 'name', 'github_login', 'avatar_url'])
            ->map(fn (User $person): array => ['login' => (string) $person->github_login, 'name' => $person->name, 'avatarUrl' => $person->avatar_url])
            ->all();

        return array_values($people);
    }

    /**
     * What the menu needs to merge, mark ready or fix one pull request, read from what Yak stores and caches.
     *
     * @param  array<string, ActionRunShape>  $runs
     * @param  ReviewStatus|null  $reviewStatus
     * @return MergeFacts
     */
    private function mergeFacts(ThreadRepository $row, Thread $thread, ?User $viewer, ?string $login, ?Repository $repository, bool $isYakReviewing, ?int $position, array $runs, ?array $reviewStatus): array
    {
        $head = $row->pull_request_head_sha;
        $reviews = $row->pull_request_reviews ?? [];
        $isReviewedByYou = $login !== null && $head !== null && (
            (($reviews[$login]['state'] ?? null) === 'approved' && ($reviews[$login]['commitSha'] ?? $head) === $head)
            || (($row->pull_request_reviewed_marks ?? [])[$login] ?? null) === $head
        );
        $isOwn = $login !== null && $row->pull_request_author_login !== null && strcasecmp($row->pull_request_author_login, $login) === 0;
        $selfReviewedSha = $isOwn ? ($row->pull_request_reviewed_marks ?? [])[$login] ?? null : null;
        $onHead = fn (array $review): bool => $head === null || ($review['commitSha'] ?? $head) === $head;
        $isOpen = $row->hasOpenPullRequest();
        $settings = $isOpen ? RepositoryMergeSettings::forPage($row->repo, $thread) : null;
        $checks = $isOpen && $repository !== null ? $this->requiredChecks($row, $repository) : ['required' => null, 'optionalFailures' => []];
        $rowRuns = [];

        foreach (ChangePullRequestJob::ACTIONS as $action) {
            $key = ChangePullRequestJob::kindFor($action, $row->id);

            if (isset($runs[$key])) {
                $rowRuns[$action] = $runs[$key];
            }
        }

        if (isset($runs[MergePullRequestJob::kindFor($row->id)])) {
            $rowRuns['merge'] = $runs[MergePullRequestJob::kindFor($row->id)];
        }

        return [
            'branch' => $row->branch,
            'isDraft' => $row->pull_request_is_draft,
            'headSha' => $head,
            'mergeableState' => $row->pull_request_mergeable_state,
            'hasConflicts' => $row->pull_request_mergeable_state === 'dirty',
            'requiredChecks' => $checks['required'],
            'optionalFailures' => $checks['optionalFailures'],
            'yakReview' => ['status' => $isYakReviewing ? 'running' : 'none'],
            'reviewStatus' => $reviewStatus,
            'approval' => [
                'approvedBy' => array_keys(array_filter($reviews, fn (array $review): bool => $review['state'] === 'approved' && $onHead($review))),
                'changesRequestedBy' => array_keys(array_filter($reviews, fn (array $review): bool => $review['state'] === 'changes_requested')),
                'requestedReviewers' => $row->pull_request_requested_reviewers ?? [],
                'isReviewedByYou' => $isReviewedByYou,
                // The app still reads this.
                'canMarkReviewed' => $isOpen && $isOwn && $head !== null && ! $isReviewedByYou,
                'isOwn' => $isOwn,
                'isAskedOfYou' => $login !== null && in_array($login, $row->pull_request_requested_reviewers ?? [], true),
                'selfReview' => match ($selfReviewedSha) {
                    null => 'none',
                    $head => 'current',
                    default => 'older',
                },
            ],
            'merge' => [
                'isMergeable' => MergeAllPlan::isMergeable($row),
                'position' => $position,
                'methods' => $settings === null ? null : array_map(fn (string $method): array => ['method' => $method, 'label' => match ($method) {
                    'squash' => 'Squash and merge',
                    'merge' => 'Create a merge commit',
                    default => 'Rebase and merge',
                }, 'isAllowed' => $settings[$method]], RepositoryMergeSettings::METHODS),
                'defaultMethod' => RepositoryMergeSettings::defaultMethod($settings, $viewer),
                'deletesBranchOnMerge' => (bool) ($settings['deletesBranchOnMerge'] ?? false),
            ],
            'actionRuns' => $rowRuns,
        ];
    }

    /**
     * Each run with who started it, so a page can say "Merged by you" only to the person who merged.
     *
     * @param  array<string, array{id: int, kind: string, status: 'pending'|'done'|'failed', message: ?string, result: array<string, mixed>|null, startedAt: string, finishedAt: ?string}>  $runs
     * @return array<string, ActionRunShape>
     */
    private function withStarters(array $runs, ?User $viewer): array
    {
        $starters = ActionRun::query()->whereIn('id', array_column($runs, 'id'))->with('startedBy:id,name')->get()->keyBy('id');

        return array_map(function (array $run) use ($starters, $viewer): array {
            $starter = $starters->get($run['id'])?->startedBy;

            return [...$run, 'startedBy' => $starter === null ? null : ['name' => $starter->name, 'isYou' => $starter->id === $viewer?->id]];
        }, $runs);
    }

    /**
     * "11 of 11 required" and the names of the failing checks that are not required, from the cached branch protection.
     *
     * @return array{required: ?array{passed: int, total: int}, optionalFailures: list<string>}
     */
    private function requiredChecks(ThreadRepository $row, Repository $repository): array
    {
        $fetched = RepositoryRemoteReads::requiredChecks($repository);

        if (! is_array($fetched['data'])) {
            return ['required' => null, 'optionalFailures' => []];
        }

        /** @var array{present: bool, names: list<string>} $protection */
        $protection = $fetched['data'];
        $names = $protection['names'];
        $failing = array_column(array_filter($row->ci_checks ?? [], fn (array $check): bool => $check['state'] === 'failing'), 'name');

        if (! $protection['present']) {
            return ['required' => null, 'optionalFailures' => $failing];
        }

        // Only the check-suite webhook stores the per-check list, and it stores an empty one when GitHub does not answer; a row without a list says nothing about each check.
        if ($names === [] || empty($row->ci_checks)) {
            return ['required' => null, 'optionalFailures' => []];
        }

        $passed = count(array_filter($row->ci_checks ?? [], fn (array $check): bool => in_array($check['name'], $names, true) && $check['state'] === 'passing'));

        return ['required' => ['passed' => $passed, 'total' => count($names)], 'optionalFailures' => array_values(array_diff($failing, $names))];
    }

    /**
     * Failing checks that block a merge. GitHub's `unstable` on a base that requires checks means only optional ones fail.
     */
    private function isFailing(ThreadRepository $row): bool
    {
        return $row->ci_status === 'failing' && ! ($row->base_has_required_checks && $row->pull_request_mergeable_state === 'unstable');
    }

    /**
     * @param  array<int, ThreadRepository>  $rows
     * @return 'none'|'waiting_for_ci'|'blocked'|'no_answer'|'ready'|'partial'|'done'
     */
    private function state(array $rows, int $openCount): string
    {
        if ($rows === []) {
            return 'none';
        }

        if ($openCount === 0) {
            return 'done';
        }

        $open = array_filter($rows, fn (ThreadRepository $row): bool => $row->hasOpenPullRequest());

        if (array_filter($open, fn (ThreadRepository $row): bool => $this->isFailing($row)) !== []) {
            return 'blocked';
        }

        if (array_filter($open, fn (ThreadRepository $row): bool => $row->hasUnansweredChecks()) !== []) {
            return 'no_answer';
        }

        if ($openCount < count($rows)) {
            return 'partial';
        }

        if (array_filter($open, fn (ThreadRepository $row): bool => $row->ci_status === 'running') !== []) {
            return 'waiting_for_ci';
        }

        return 'ready';
    }

    /**
     * @param  array<int, ThreadRepository>  $openRows
     * @return array{title: string, body: string, tone: 'info'|'danger'|'success'}
     */
    private function banner(string $state, ?ThreadRepository $failing, int $endedCount, int $totalCount, array $openRows): array
    {
        return match ($state) {
            'none' => ['title' => 'No pull requests yet', 'body' => 'Yak opens one pull request for each repository it changes.', 'tone' => 'info'],
            'waiting_for_ci' => ['title' => 'Waiting for CI', 'body' => 'CI is still running on one pull request. Merge in the order below once it passes.', 'tone' => 'info'],
            'blocked' => [
                'title' => 'Blocked: CI is failing in ' . Repository::githubNameFor((string) $failing?->repo),
                'body' => 'Fix it before merging in order. The other pull request does not depend on this CI job, but merging half of a change leaves ' . $this->outOfStepPair($failing, $openRows) . ' out of step.',
                'tone' => 'danger',
            ],
            'no_answer' => [
                'title' => 'No answer from CI',
                'body' => 'CI did not answer for the last commit in ' . implode(' and ', array_map(fn (ThreadRepository $row): string => Repository::githubNameFor($row->repo), array_filter($openRows, fn (ThreadRepository $row): bool => $row->hasUnansweredChecks()))) . '. Look at CI before you merge.',
                'tone' => 'danger',
            ],
            'partial' => ['title' => 'Partly merged', 'body' => "{$endedCount} of {$totalCount} pull requests are done. Merge the rest in the order below.", 'tone' => 'info'],
            'ready' => ['title' => 'Ready to merge', 'body' => (array_filter($openRows, fn (ThreadRepository $row): bool => $row->ci_status === null) === [] ? 'CI passed. ' : '') . 'Merge in the order below.', 'tone' => 'success'],
            default => ['title' => 'All pull requests are done', 'body' => 'Every pull request of this thread has been merged or closed.', 'tone' => 'success'],
        };
    }

    /**
     * @param  array<int, ThreadRepository>  $openRows
     */
    private function outOfStepPair(?ThreadRepository $failing, array $openRows): string
    {
        $others = array_values(array_filter($openRows, fn (ThreadRepository $row): bool => $row->id !== $failing?->id));

        if ($failing === null || count($openRows) !== 2 || count($others) !== 1) {
            return 'the repositories';
        }

        return 'the ' . $failing->shortName() . ' and the ' . $others[0]->shortName();
    }

    /**
     * What the person can expect from each repository of the thread.
     *
     * @return list<string>
     */
    private function expectations(Thread $thread): array
    {
        $lines = [];
        $hasOpened = false;

        foreach (ThreadRepository::query()->where('thread_id', $thread->id)->orderBy('id')->get() as $row) {
            if ($row->isWorkspace()) {
                continue;
            }

            if (! $row->isChangesRepo()) {
                $lines[] = "{$row->repo} is read only";

                continue;
            }

            $lines[] = $hasOpened ? "{$row->repo} waits for it" : "{$row->repo} opens first";
            $hasOpened = true;
        }

        return $lines;
    }

    /**
     * @return ?array{status: string, passedChecks: int, totalChecks: int, checks: list<array{name: string, state: string, durationSeconds: ?int, excerpt: ?string}>}
     */
    private function ci(ThreadRepository $row): ?array
    {
        if ($row->ci_status === null) {
            return null;
        }

        $checks = [];

        foreach ($row->ci_checks ?? [] as $check) {
            // Yak's own check is shown with the reviews, not with CI.
            if (ReviewWording::isCheckName($check['name'])) {
                continue;
            }

            $checks[] = [
                'name' => $check['name'],
                'state' => $check['state'],
                'durationSeconds' => $check['durationSeconds'] ?? null,
                'excerpt' => $check['excerpt'] ?? null,
            ];
        }

        return [
            'status' => $row->ci_status,
            'passedChecks' => count(array_filter($checks, fn (array $check): bool => $check['state'] === 'passing')),
            'totalChecks' => count($checks),
            'checks' => $checks,
        ];
    }

    /**
     * @return list<array{repo: string, role: string, reason: 'context'|'unchanged'|'pending', note: string}>
     */
    private function withoutPullRequest(Thread $thread): array
    {
        $listed = [];

        $rows = ThreadRepository::query()->where('thread_id', $thread->id)->whereNull('pull_request_url')->orderBy('id')->get();
        $scratchCounts = ThreadDiffRepository::query()
            ->whereHas('diff', fn ($query) => $query->where('thread_id', $thread->id))
            ->pluck('files_count', 'repo');

        foreach ($rows as $row) {
            $reason = ! $row->isChangesRepo() ? 'context' : ($row->branch !== null || $row->ci_status !== null ? 'pending' : 'unchanged');

            $listed[] = [
                'repo' => Repository::githubNameFor($row->repo),
                'role' => $row->role->value,
                'reason' => $reason,
                'note' => match ($reason) {
                    'context' => ($scratchCounts[$row->repo] ?? 0) > 0
                        ? "No pull request. Yak left {$scratchCounts[$row->repo]} scratch files there, and they go away with the sandbox."
                        : 'No pull request.',
                    'pending' => 'The pull request opens once CI passes.',
                    default => 'No commits here, so no pull request.',
                },
            ];
        }

        return $listed;
    }

    private static function initials(string $slug): string
    {
        return Str::upper(Str::substr(Str::afterLast($slug, '/'), 0, 2));
    }
}
