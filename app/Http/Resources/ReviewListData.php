<?php

namespace App\Http\Resources;

use App\Models\PrReview;
use App\Models\PrReviewFinding;
use App\Models\PrReviewRating;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Models\ReviewDraft;
use App\Models\User;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Reviews\PullRequestSync;
use App\Services\Reviews\ReviewQueue;
use App\Services\Threads\ThreadReviews;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * The open pull requests of the Reviews list, as one person sees them. The browser does the views, filters, groups and
 * order; this says what each pull request is to the person.
 *
 * @phpstan-type ReviewRow array{id: int, repo: string, number: int, title: string, href: string, issues: list<string>, isDraft: bool, author: array{login: string, name: string, isYou: bool, isYak: bool}, approvedBy: list<string>, unsentComments: int, yakReview: 'ok'|'notes'|'none', additions: int, deletions: int, openedAt: ?string, updatedAt: ?string, isAsked: bool, isMine: bool, isNobodys: bool, isOthers: bool, isReviewed: bool, since: ?string, step: 'asked'|'new-commits'|'changes-requested'|'ready'|'waiting'|'ask-reviewer'|'to-self-review'|'reviewed'|'nobody'|'others'}
 */
class ReviewListData
{
    /**
     * @return array{state: 'not_connected'|'loading'|'unreachable'|'ready', rows: list<ReviewRow>}
     */
    public static function for(User $user): array
    {
        if (! $user->hasLinkedGitHub()) {
            return ['state' => 'not_connected', 'rows' => []];
        }

        $rows = self::rows($user);

        if ($rows !== []) {
            return ['state' => 'ready', 'rows' => $rows];
        }

        $unread = self::unread($user);

        return [
            'state' => match (true) {
                $unread->contains(fn (Repository $repository): bool => Cache::has(PullRequestSync::failedKey($repository))) => 'unreachable',
                $unread->isNotEmpty() => 'loading',
                default => match (app(RepositoryPeople::class)->stateFor($user, app(RepositoryPeople::class)->newestRead())) {
                    'reading' => 'loading',
                    'unreachable' => 'unreachable',
                    default => 'ready',
                },
            },
            'rows' => [],
        ];
    }

    /**
     * The repositories of the person whose pull requests Yak never read.
     *
     * @return EloquentCollection<int, Repository>
     */
    public static function unread(User $user): EloquentCollection
    {
        $query = Repository::selectable()->withoutVisibilityScope()->where('is_workspace', false)->whereNull('pull_requests_synced_at');
        app(RepositoryPeople::class)->scopeRepositories($query, $user);

        return $query->get();
    }

    /** How many pull requests wait for this person's review. */
    public static function countFor(User $user): int
    {
        return ReviewQueue::waitingFor($user)->count();
    }

    /**
     * @return list<ReviewRow>
     */
    private static function rows(User $user): array
    {
        $pullRequests = ReviewQueue::open($user);

        if ($pullRequests->isEmpty()) {
            return [];
        }

        $login = PullRequest::login($user->github_login);
        $bot = ReviewQueue::bot();
        $people = User::query()->whereNotNull('github_login')->get(['name', 'github_login'])
            ->mapWithKeys(fn (User $person): array => [PullRequest::login($person->github_login) => $person->name])->all();
        $repos = $pullRequests->pluck('repo')->unique()->values()->all();
        $numbers = $pullRequests->pluck('number')->unique()->values()->all();
        $key = fn (string $repo, int $number): string => "{$repo}#{$number}";

        $reviews = PrReview::query()->withoutGlobalScopes()->whereIn('repo', $repos)->whereIn('pr_number', $numbers)->orderBy('id')->get(['id', 'repo', 'pr_number', 'verdict', 'review_scope', 'dismissed_at'])
            ->groupBy(fn (PrReview $review): string => $key($review->repo, (int) $review->pr_number));
        $findings = PrReviewFinding::query()->withoutGlobalScopes()->open()->where('placement', '!=', PrReviewFinding::PLACEMENT_CAPPED)->whereIn('repo', $repos)->whereIn('pr_number', $numbers)
            // "Not a problem" closes a finding for the person who said so, as on the review page.
            ->whereNotIn('id', PrReviewRating::query()->where('user_id', $user->id)->where('value', 'down')->whereNotNull('pr_review_finding_id')->select('pr_review_finding_id'))
            ->get(['id', 'repo', 'pr_number', 'pr_review_id', 'resolution_status'])
            ->groupBy(fn (PrReviewFinding $finding): string => $key($finding->repo, $finding->pr_number));

        $slugs = Repository::query()->withoutGlobalScopes()->whereIn('slug', $repos)->pluck('slug', 'id');
        $selfReviewed = ReviewDraft::query()->where('user_id', $user->id)->whereIn('repository_id', $slugs->keys())->whereNotNull('self_reviewed_sha')->get()
            ->mapWithKeys(fn (ReviewDraft $draft): array => [$key($slugs[$draft->repository_id], $draft->number) => $draft->self_reviewed_sha])->all();

        $rows = [];

        foreach ($pullRequests as $pullRequest) {
            $name = fn (string $of): string => $people[$of] ?? (($of === $bot) ? 'Yak' : ($pullRequest->reviewOf($of)['name'] ?? $of));
            $at = $key($pullRequest->repo, $pullRequest->number);
            $others = array_diff_key($pullRequest->reviews ?? [], [$pullRequest->author_login => true, $bot => true]);
            $isMine = $pullRequest->author_login === $login;
            $isAsked = $pullRequest->isWaitingFor($login, $bot);
            $review = $pullRequest->reviewOf($login);
            $isReviewed = ! $isMine && $review !== null;
            $isAssigned = ($pullRequest->requested_reviewers ?? []) !== []
                || ($pullRequest->author_login === $bot && array_diff($pullRequest->assignees ?? [], [$login]) !== [])
                || array_diff_key($others, [$login => true]) !== [];
            $isOthers = ! $isMine && ! $isAsked && $isAssigned;
            $isNobodys = ! $isMine && ! $isAsked && ! $isAssigned && $others === [];
            $approvedBy = array_keys(array_filter($others, fn (array $of): bool => $of['state'] === 'approved' && ! $of['dismissed']));

            $rows[] = [
                'id' => $pullRequest->id,
                'repo' => $pullRequest->repo,
                'number' => $pullRequest->number,
                'title' => $pullRequest->title,
                'href' => route('reviews.show', [$pullRequest->repo, $pullRequest->number], false),
                'issues' => $pullRequest->linear_issues ?? [],
                'isDraft' => $pullRequest->is_draft,
                'author' => [
                    'login' => $pullRequest->author_login,
                    'name' => $name($pullRequest->author_login),
                    'isYou' => $isMine,
                    'isYak' => $pullRequest->author_login === $bot,
                ],
                'approvedBy' => array_map($name, $approvedBy),
                'unsentComments' => (int) ($pullRequest->unsent_comments[$login] ?? 0),
                'yakReview' => self::yakReview($reviews->get($at) ?? collect(), $findings->get($at) ?? collect()),
                'additions' => $pullRequest->additions,
                'deletions' => $pullRequest->deletions,
                'openedAt' => $pullRequest->opened_at?->toIso8601String(),
                'updatedAt' => $pullRequest->github_updated_at?->toIso8601String(),
                'isAsked' => $isAsked,
                'isMine' => $isMine,
                'isNobodys' => $isNobodys,
                'isOthers' => $isOthers,
                'isReviewed' => $isReviewed,
                'since' => $isReviewed ? self::since($pullRequest, $login) : null,
                'step' => $isMine ? self::selfStep($pullRequest, array_filter([$selfReviewed[$at] ?? null, $review['commitSha'] ?? null]), $others, $approvedBy) : self::otherStep($isAsked, $isReviewed, $isOthers),
            ];
        }

        return $rows;
    }

    /**
     * @param  Collection<int, PrReview>  $reviews  oldest first
     * @param  Collection<int, PrReviewFinding>  $openFindings
     * @return 'ok'|'notes'|'none'
     */
    private static function yakReview(Collection $reviews, Collection $openFindings): string
    {
        $current = $reviews->whereNull('dismissed_at')->last();

        if ($current === null) {
            return 'none';
        }

        return ThreadReviews::liveFindings($reviews, $openFindings)->isNotEmpty() || str_contains(strtolower((string) $current->verdict), 'request') ? 'notes' : 'ok';
    }

    /**
     * @return 'asked'|'reviewed'|'others'|'nobody'
     */
    private static function otherStep(bool $isAsked, bool $isReviewed, bool $isOthers): string
    {
        if ($isAsked) {
            return 'asked';
        }

        if ($isReviewed) {
            return 'reviewed';
        }

        return $isOthers ? 'others' : 'nobody';
    }

    private static function since(PullRequest $pullRequest, string $login): string
    {
        if (! $pullRequest->hasNewCommitsSince($login)) {
            return 'You reviewed it before';
        }

        // Unknown when Yak did not see the review arrive, and wrong after a force push.
        $then = $pullRequest->reviewOf($login)['commits'] ?? null;
        $new = $then === null ? 0 : $pullRequest->commits - $then;

        return match (true) {
            $new === 1 => '1 new commit since your review',
            $new > 1 => "{$new} new commits since your review",
            default => 'New commits since your review',
        };
    }

    /**
     * The next step of the person's own pull request.
     *
     * @param  array<int, string>  $reviewedCommits  what the person looked at last, on the review page and on GitHub
     * @param  array<string, array{state: string, commitSha: string|null, commits: int|null, dismissed: bool, name: string, approvedSha?: string|null}>  $others
     * @param  list<string>  $approvedBy
     * @return 'new-commits'|'changes-requested'|'ready'|'waiting'|'ask-reviewer'|'to-self-review'
     */
    private static function selfStep(PullRequest $pullRequest, array $reviewedCommits, array $others, array $approvedBy): string
    {
        $asksForChanges = array_any($others, fn (array $review): bool => $review['state'] === 'changes_requested');

        return match (true) {
            $reviewedCommits !== [] && ! in_array($pullRequest->head_sha, $reviewedCommits, true) => 'new-commits',
            $asksForChanges => 'changes-requested',
            $approvedBy !== [] && ! $pullRequest->is_draft && $pullRequest->checks !== 'failing' => 'ready',
            $reviewedCommits === [] => 'to-self-review',
            ($pullRequest->requested_reviewers ?? []) === [] && $others === [] => 'ask-reviewer',
            default => 'waiting',
        };
    }
}
