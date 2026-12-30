<?php

namespace App\Services;

use App\Enums\RepositoryRole;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\ExistingWork\OpenWorkList;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use App\Services\Threads\Preview\ThreadPreviewPanelState;
use App\Services\Threads\ThreadList;
use Illuminate\Database\Eloquent\Builder;

/**
 * The command palette's search: threads, repositories and pull requests the
 * viewer may see. Runs a fixed number of queries whatever the row count.
 */
class PaletteSearch
{
    public const LIMIT = 10;

    private const MINIMUM_LENGTH = 2;

    public function __construct(
        private ThreadPreviewPanelState $previews,
        private ThreadPreviewDevServer $devServer,
        private OpenWorkList $openWork,
    ) {}

    /**
     * @return array{threads: list<Thread>, previewUrls: array<int, ?string>, repositories: list<Repository>, pullRequests: list<array{number: int, title: string, repo: string, url: string, threadId: ?string, reviewUrl: ?string, hasFindings: bool}>}
     */
    public function search(User $user, string $query): array
    {
        $query = trim($query);

        if (mb_strlen($query) < self::MINIMUM_LENGTH) {
            return ['threads' => [], 'previewUrls' => [], 'repositories' => [], 'pullRequests' => []];
        }

        $pattern = ThreadList::likePattern($query);
        $number = self::pullRequestNumber($query);

        $threads = $this->threads($user, $pattern, $this->publicId($query));

        return [
            'threads' => $threads,
            'previewUrls' => $this->previewUrls($threads),
            'repositories' => $this->repositories($pattern, $user),
            'pullRequests' => $this->pullRequests($user, $pattern, $number),
        ];
    }

    /**
     * Open pull requests on GitHub with the number in the query that the search did not find in Yak, so a person can
     * start a thread on one. GitHub is read in a queued job: the first answer is `loading` and the palette asks again.
     *
     * @param  list<array{repo: string, number: int}>  $found  the pull requests the search already has
     * @return array{state: string, pullRequests: list<array{number: int, title: string, repo: string, url: string, isDraft: bool}>}|null
     */
    public function pullRequestsOnGitHub(User $user, string $query, array $found): ?array
    {
        $number = self::pullRequestNumber(trim($query));

        if ($number === null || $number < 1) {
            return null;
        }

        $fetched = $this->openWork->readByNumber($user, $number);
        $known = array_map(fn (array $pullRequest): string => strtolower("{$pullRequest['repo']}#{$pullRequest['number']}"), $found);
        $pullRequests = [];

        foreach ((array) $fetched['data'] as $pullRequest) {
            // The answer is shared by everyone who asks, so what the person cannot open is left out here.
            if (app(RepositoryPeople::class)->canSeeSlug($user, $pullRequest['repo']) && ! in_array(strtolower("{$pullRequest['repo']}#{$pullRequest['number']}"), $known, true)) {
                $pullRequests[] = ['number' => $pullRequest['number'], 'title' => $pullRequest['title'], 'repo' => $pullRequest['repo'], 'url' => $pullRequest['url'], 'isDraft' => $pullRequest['isDraft']];
            }
        }

        return ['state' => $fetched['state'], 'pullRequests' => $pullRequests];
    }

    /** The number in a query that is only a pull request number, such as `695` or `#695`. */
    private static function pullRequestNumber(string $query): ?int
    {
        return preg_match('/^#?(\d{1,9})$/', $query, $matches) === 1 ? (int) $matches[1] : null;
    }

    /**
     * Preview addresses keyed by thread id. The dev server states of the threads that can have one come from a
     * single cache read.
     *
     * @param  list<Thread>  $threads
     * @return array<int, ?string>
     */
    private function previewUrls(array $threads): array
    {
        $withHostname = array_filter($threads, fn (Thread $thread): bool => $thread->preview_hostname !== null);
        $states = $this->devServer->states($withHostname);
        $urls = [];

        foreach ($threads as $thread) {
            $urls[$thread->id] = $this->previews->loadedUrlFor($thread, $states[$thread->id] ?? null);
        }

        return $urls;
    }

    /**
     * The thread id in a query that is an id, or a thread address ending in one (before any query or fragment), so a person can jump to a thread
     * without typing its URL.
     */
    private function publicId(string $query): ?string
    {
        return preg_match('~(?:^|/)([0-9a-hjkmnp-tv-z]{8})/?(?:[?#].*)?$~', mb_strtolower($query), $matches) === 1 ? $matches[1] : null;
    }

    /**
     * @return list<Thread>
     */
    private function threads(User $user, string $pattern, ?string $publicId): array
    {
        $threads = Thread::query()
            ->withoutVisibilityScope()
            ->visibleTo($user)
            ->select('threads.*')
            ->addSelect(['latest_run_id' => ThreadList::latestRunId()])
            ->where(fn (Builder $match) => $match
                ->whereRaw("lower(threads.title) like ? escape '!'", [$pattern])
                ->orWhereRaw("lower(threads.repo) like ? escape '!'", [$pattern])
                ->orWhereRaw("lower(threads.branch) like ? escape '!'", [$pattern])
                ->when($publicId !== null, fn (Builder $query) => $query->orWhere('threads.public_id', $publicId)))
            ->with(['root', 'repositories' => fn ($repositories) => $repositories->where('role', '!=', RepositoryRole::Context->value)->whereNotNull('pull_request_url')->orderBy('id')])
            ->when($publicId !== null, fn (Builder $query) => $query->orderByRaw('threads.public_id = ? desc', [$publicId]))
            ->orderByRaw("threads.status = 'open' desc")
            ->orderByRaw('threads.last_activity_at is null')
            ->orderByDesc('threads.last_activity_at')
            ->orderByDesc('threads.id')
            ->limit(self::LIMIT)
            ->get();

        return array_values($threads->all());
    }

    /**
     * @return list<Repository>
     */
    private function repositories(string $pattern, User $user): array
    {
        $repositories = Repository::query()->selectable()
            ->tap(fn (Builder $open) => app(RepositoryPeople::class)->scopeRepositories($open, $user))
            ->where(fn (Builder $match) => $match
                ->whereRaw("lower(slug) like ? escape '!'", [$pattern])
                ->orWhereRaw("lower(name) like ? escape '!'", [$pattern]))
            ->orderBy('name')
            ->limit(self::LIMIT)
            ->get();

        return array_values($repositories->all());
    }

    /**
     * Pull requests of visible threads, then reviewed pull requests, one row per pull request. Neither table
     * stores a pull request title, so a row matches on its number, repository or thread title.
     *
     * @return list<array{number: int, title: string, repo: string, url: string, threadId: ?string, reviewUrl: ?string, hasFindings: bool}>
     */
    private function pullRequests(User $user, string $pattern, ?int $number): array
    {
        $rows = [];

        $threadPullRequests = Thread::query()
            ->withoutVisibilityScope()
            ->visibleTo($user)
            ->join('thread_repositories', 'thread_repositories.thread_id', '=', 'threads.id')
            ->where('thread_repositories.role', '!=', RepositoryRole::Context->value)
            ->whereNotNull('thread_repositories.pull_request_url')
            ->whereNotNull('thread_repositories.pull_request_number')
            ->where(fn (Builder $match) => $match
                ->when($number !== null, fn (Builder $query) => $query->where('thread_repositories.pull_request_number', $number))
                ->orWhereRaw("lower(threads.title) like ? escape '!'", [$pattern])
                ->orWhereRaw("lower(thread_repositories.repo) like ? escape '!'", [$pattern]))
            ->orderByDesc('threads.last_activity_at')
            ->orderBy('thread_repositories.id')
            ->limit(self::LIMIT)
            ->get(['threads.public_id', 'threads.title', 'thread_repositories.thread_id', 'thread_repositories.repo', 'thread_repositories.pull_request_number', 'thread_repositories.pull_request_url']);

        foreach ($threadPullRequests as $row) {
            $url = (string) $row->getAttribute('pull_request_url');
            $rows[$url] = [
                'number' => (int) $row->getAttribute('pull_request_number'),
                'title' => $row->title,
                'repo' => $row->repo,
                'url' => $url,
                'threadId' => $row->public_id,
                'reviewUrl' => null,
                'hasFindings' => false,
            ];
        }

        $reviews = PrReview::query()
            ->whereNotExists(ThreadRepository::query()
                ->selectRaw('1')
                ->whereColumn('thread_repositories.pull_request_url', 'pr_reviews.pr_url')
                ->whereNotIn('thread_repositories.thread_id', Thread::query()->withoutVisibilityScope()->visibleTo($user)->select('threads.id'))
                ->toBase())
            ->selectRaw('repo, pr_number, max(pr_url) as pr_url, max(submitted_at) as latest_review_at')
            ->where(fn (Builder $match) => $match
                ->when($number !== null, fn (Builder $query) => $query->where('pr_number', $number))
                ->orWhereRaw("lower(repo) like ? escape '!'", [$pattern]))
            ->groupBy('repo', 'pr_number')
            ->orderByDesc('latest_review_at')
            ->limit(self::LIMIT)
            ->get();

        $withReviewPage = Repository::query()->whereIn('slug', $reviews->pluck('repo'))->where('is_workspace', false)->pluck('slug')->all();

        foreach ($reviews as $review) {
            $reviewUrl = in_array($review->repo, $withReviewPage, true) ? route('reviews.show', [$review->repo, $review->pr_number]) : null;

            $url = (string) $review->pr_url;

            if (isset($rows[$url])) {
                $rows[$url]['reviewUrl'] = $reviewUrl;
                $rows[$url]['hasFindings'] = true;

                continue;
            }

            $rows[$url] = [
                'number' => (int) $review->pr_number,
                'title' => "{$review->repo} #{$review->pr_number}",
                'repo' => $review->repo,
                'url' => $url,
                'threadId' => null,
                'reviewUrl' => $reviewUrl,
                'hasFindings' => true,
            ];
        }

        return array_slice(array_values($rows), 0, self::LIMIT);
    }
}
