<?php

namespace App\Http\Controllers\PrReviews;

use App\Http\Controllers\Controller;
use App\Http\Resources\PrReviewInProgressData;
use App\Http\Resources\ReviewTuningData;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\PrReviewCommentReaction;
use App\Models\PrReviewFinding;
use App\Models\PrReviewRating;
use App\Services\ReviewFindings\ReviewRatings;
use App\Support\ListArrangement;
use App\Support\ListFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;
use Inertia\ScrollProp;

class PrReviewFeedbackController extends Controller
{
    /** @var list<string> */
    private const array SORTABLE_COLUMNS = ['submitted_at', 'severity', 'category', 'file_path', 'thumbs_up', 'thumbs_down'];

    public function __invoke(Request $request): Response
    {
        $repo = ListFilter::values($request, 'repo');
        $severity = ListFilter::values($request, 'severity');
        $category = ListFilter::values($request, 'category');
        $scope = ListFilter::values($request, 'scope');
        $reviewer = ListFilter::values($request, 'reviewer');
        $reactions = $request->boolean('reactions');
        $sort = $request->string('sort', 'submitted_at')->toString();
        $dir = $request->string('dir', 'desc')->toString() === 'asc' ? 'asc' : 'desc';
        $tab = $request->string('tab', 'all')->toString();
        $tab = $tab === 'suggestions' && $request->user()?->isAdmin() !== true ? 'all' : $tab;

        $arrangement = ListArrangement::for($request->user(), 'pr-reviews');
        $sortColumn = in_array($sort, self::SORTABLE_COLUMNS, true) ? $sort : 'submitted_at';

        return Inertia::render('PrReviews/Index', [
            'comments' => fn () => $this->paginatedComments($repo, $severity, $category, $scope, $reviewer, $reactions, $sortColumn, $dir, ListArrangement::levels($arrangement)),
            'inProgress' => fn () => PrReviewInProgressData::list($repo),
            'stats' => fn () => $this->stats(),
            'reviewerStats' => fn () => $this->reviewerStats(),
            // Only an admin can answer a suggestion, so only an admin is sent them.
            'tuning' => fn (): ?array => $request->user()?->isAdmin() === true ? ReviewTuningData::forAdmin() : null,
            'arrangement' => $arrangement,
            'filters' => [
                'repo' => $repo,
                'severity' => $severity,
                'category' => $category,
                'scope' => $scope,
                'reviewer' => $reviewer,
                'reactions' => $reactions,
                'sort' => $sortColumn,
                'dir' => $dir,
                'tab' => $tab,
                'options' => fn () => [
                    'repos' => $this->distinctRepos(),
                    'categories' => $this->distinctCategories(),
                    'reviewers' => $this->distinctReviewers(),
                ],
            ],
        ]);
    }

    /**
     * @param  list<string>  $repo
     * @param  list<string>  $severity
     * @param  list<string>  $category
     * @param  list<string>  $scope
     * @param  list<string>  $reviewer
     * @param  'asc'|'desc'  $dir
     * @param  list<string>  $groups
     * @return ScrollProp<LengthAwarePaginator<int, array{
     *     id: int,
     *     repoSlug: ?string,
     *     prNumber: ?int,
     *     prUrl: ?string,
     *     filePath: string,
     *     lineNumber: int,
     *     severity: string,
     *     category: string,
     *     thumbsUp: int,
     *     thumbsDown: int,
     *     downReasons: list<array{label: string, count: int}>,
     * }>>
     */
    private function paginatedComments(
        array $repo,
        array $severity,
        array $category,
        array $scope,
        array $reviewer,
        bool $reactions,
        string $sort,
        string $dir,
        array $groups,
    ): ScrollProp {
        $query = PrReviewComment::query()
            ->select('pr_review_comments.*')
            // Joined through the model, so a review of a private thread gives the viewer nothing to filter, group or sort by.
            ->leftJoinSub(PrReview::query()->select(['id', 'repo', 'pr_number', 'review_scope', 'submitted_at']), 'pr_reviews', 'pr_review_comments.pr_review_id', '=', 'pr_reviews.id')
            ->with(['review', 'reactions'])
            ->when($severity !== [], fn (Builder $q) => $q->whereIn('severity', $severity))
            ->when($category !== [], fn (Builder $q) => $q->whereIn('category', $category))
            ->when($repo !== [], fn (Builder $q) => $q->whereIn('pr_reviews.repo', $repo))
            ->when($scope !== [], fn (Builder $q) => $q->whereIn('pr_reviews.review_scope', $scope))
            ->when($reviewer !== [], fn (Builder $q) => $q->whereHas('reactions', fn (Builder $r) => $r->whereIn('github_user_login', $reviewer)))
            ->when($reactions, fn (Builder $q) => $q->where(fn (Builder $qq) => $qq->where('thumbs_up', '>', 0)->orWhere('thumbs_down', '>', 0)));

        foreach ($groups as $group) {
            match ($group) {
                'severity' => $query->orderByRaw("case severity when 'must_fix' then 0 when 'should_fix' then 1 else 2 end"),
                'category' => $query->orderBy('category'),
                'repo' => $query->orderBy('pr_reviews.repo'),
                'pull_request' => $query->orderBy('pr_reviews.repo')->orderByDesc('pr_reviews.pr_number'),
                default => null,
            };
        }

        $query->orderBy($sort === 'submitted_at' ? 'pr_reviews.submitted_at' : $sort, $dir)->orderByDesc('pr_review_comments.id');

        /** @var LengthAwarePaginator<int, PrReviewComment> $comments */
        $comments = $query->paginate(50);

        $reasons = $this->downReasons(array_map(fn (PrReviewComment $comment): int => $comment->id, $comments->items()));

        $comments = $comments->through(fn (PrReviewComment $comment): array => [
            'id' => $comment->id,
            'repoSlug' => $comment->review?->repo,
            'prNumber' => $comment->review?->pr_number,
            'prUrl' => $comment->review?->pr_url,
            'filePath' => $comment->file_path,
            'lineNumber' => $comment->line_number,
            'severity' => $comment->severity,
            'category' => $comment->category,
            'thumbsUp' => $comment->thumbs_up,
            'thumbsDown' => $comment->thumbs_down,
            'downReasons' => $reasons[$comment->id] ?? [],
        ]);

        return Inertia::scroll($comments)->matchOn('data.id');
    }

    /**
     * The reasons people gave for a thumbs down, per comment.
     *
     * @param  array<int, int>  $commentIds
     * @return array<int, list<array{label: string, count: int}>>
     */
    private function downReasons(array $commentIds): array
    {
        $ratings = PrReviewRating::query()
            ->where('value', 'down')
            ->whereNotNull('reason')
            ->whereIn('pr_review_finding_id', PrReviewFinding::query()->whereIn('pr_review_comment_id', $commentIds)->select('id'))
            ->with('finding:id,pr_review_comment_id')
            ->get();

        $byComment = [];

        foreach ($ratings as $rating) {
            $commentId = $rating->finding?->pr_review_comment_id;
            $label = PrReviewRating::REASONS[(string) $rating->reason] ?? null;

            if ($commentId !== null && $label !== null) {
                $byComment[$commentId][$label] = ($byComment[$commentId][$label] ?? 0) + 1;
            }
        }

        return array_map(fn (array $counts): array => array_map(fn (string $label, int $count): array => ['label' => $label, 'count' => $count], array_keys($counts), $counts), $byComment);
    }

    /**
     * Comment counts are already one vote per person and finding (see {@see ReviewRatings::refreshComment()}); the
     * findings that have no GitHub comment, rated in Yak only, are added to them.
     *
     * @return array{reviews: int, suggestions: int, thumbsUpRate: float, mostDownvotedCategory: ?string}
     */
    private function stats(): array
    {
        $unposted = PrReviewFinding::query()->whereNull('pr_review_comment_id')->whereHas('ratings')->get(['id', 'category']);
        $tally = app(ReviewRatings::class)->tally($unposted->modelKeys());
        $downByCategory = PrReviewComment::where('thumbs_down', '>', 0)->selectRaw('category, SUM(thumbs_down) as total')->groupBy('category')->pluck('total', 'category')->map(fn (mixed $total): int => (int) $total)->all();

        foreach ($unposted as $finding) {
            $downByCategory[$finding->category] = ($downByCategory[$finding->category] ?? 0) + ($tally[$finding->id]['down'] ?? 0);
        }

        arsort($downByCategory);

        return [
            'reviews' => PrReview::count(),
            'suggestions' => PrReviewComment::where('is_suggestion', true)->count(),
            'thumbsUpRate' => $this->computeThumbsUpRate($tally),
            'mostDownvotedCategory' => ($top = array_key_first(array_filter($downByCategory))) === null ? null : (string) $top,
        ];
    }

    /**
     * @return Collection<int, array{login: string, total: int, up: int, down: int}>
     */
    private function reviewerStats(): Collection
    {
        return PrReviewCommentReaction::query()
            ->selectRaw('github_user_login, COUNT(*) as total, SUM(CASE WHEN content = \'+1\' THEN 1 ELSE 0 END) as up, SUM(CASE WHEN content = \'-1\' THEN 1 ELSE 0 END) as down')
            ->groupBy('github_user_login')
            ->get()
            ->map(fn (PrReviewCommentReaction $row): array => [
                'login' => $row->github_user_login,
                'total' => (int) $row->total,
                'up' => (int) $row->up,
                'down' => (int) $row->down,
            ]);
    }

    /**
     * @param  array<int, array{up: int, down: int}>  $unpostedTally  votes on findings that have no comment
     */
    private function computeThumbsUpRate(array $unpostedTally): float
    {
        $total = PrReviewComment::where(fn (Builder $q) => $q->where('thumbs_up', '>', 0)->orWhere('thumbs_down', '>', 0))->count() + count($unpostedTally);

        if ($total === 0) {
            return 0.0;
        }

        $positive = PrReviewComment::where('thumbs_up', '>', 0)->whereColumn('thumbs_up', '>=', 'thumbs_down')->count()
            + count(array_filter($unpostedTally, fn (array $votes): bool => $votes['up'] > 0 && $votes['up'] >= $votes['down']));

        return round(($positive / $total) * 100, 1);
    }

    /**
     * @return array<int, string>
     */
    private function distinctRepos(): array
    {
        return PrReview::query()->distinct()->pluck('repo')->sort()->values()->all();
    }

    /**
     * @return array<int, string>
     */
    private function distinctCategories(): array
    {
        return PrReviewComment::query()->distinct()->pluck('category')->sort()->values()->all();
    }

    /**
     * @return array<int, string>
     */
    private function distinctReviewers(): array
    {
        return PrReviewCommentReaction::query()->distinct()->pluck('github_user_login')->sort()->values()->all();
    }
}
