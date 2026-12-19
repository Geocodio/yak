<?php

namespace App\Services\Threads\PullRequests;

use App\Channels\GitHub\AllowedPeople;
use App\Channels\GitHub\AppService;
use App\Jobs\Threads\AdvanceReviewLoopJob;
use App\Models\PrTeammateReview;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Models\ThreadRepository;
use App\Services\Threads\Reviews\ReviewAddressFlow;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\ThreadPageRevision;
use Carbon\CarbonImmutable;

/**
 * Copies what people other than Yak said in review of a pull request a thread holds: each submitted review and
 * each review thread with its comments and whether GitHub calls it resolved. Calls GitHub, so only a queued job
 * runs it. Both lists are read before anything is written, so a failed read leaves what is stored as it was.
 */
class TeammateReviewSync
{
    private const STATES = [
        'approved' => 'approved',
        'changes_requested' => 'changes_requested',
        'commented' => 'commented',
        'dismissed' => 'dismissed',
    ];

    public function __construct(private readonly AppService $github, private readonly AllowedPeople $allowedPeople) {}

    public function sync(string $repoFullName, int $prNumber): void
    {
        $slug = Repository::resolveFromGitHub(null, $repoFullName)?->slug;
        $row = $slug === null ? null : ThreadRepository::query()
            ->where('repo', $slug)
            ->where('pull_request_number', $prNumber)
            ->whereNotNull('pull_request_url')
            ->latest('id')
            ->first();

        if ($slug === null || $row === null) {
            return;
        }

        $installationId = (int) config('yak.channels.github.installation_id');
        $reviews = $this->github->listPullRequestReviews($installationId, $repoFullName, $prNumber);
        $threads = $this->github->listReviewThreadsWithComments($installationId, $repoFullName, $prNumber);
        $botLogin = $this->github->appBotLogin();
        $prUrl = (string) $row->pull_request_url;

        // Rows from before authors were checked are completed here. That is no news, so the sweep takes them up in its order.
        $isCompletion = PrTeammateReview::query()->where('pr_url', $prUrl)->whereNull('author_permitted')->exists()
            || PrTeammateReviewThread::query()->where('pr_url', $prUrl)->whereNull('author_permitted')->exists();
        $hasNewReview = $this->storeReviews($slug, $repoFullName, $prNumber, $prUrl, $reviews, $botLogin);
        $hasNewThread = $this->storeThreads($slug, $repoFullName, $prNumber, $prUrl, $threads, $botLogin);

        ThreadPageRevision::bumpForPullRequest($prUrl);
        rescue(fn () => app(ReviewAddressFlow::class)->teammatesChanged($prUrl));

        if ($hasNewReview || $hasNewThread) {
            rescue(fn () => app(ReviewLoop::class)->teammateActed($prUrl));
        }

        if (! $isCompletion || $hasNewReview || $hasNewThread) {
            rescue(fn () => AdvanceReviewLoopJob::dispatch($prUrl));
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $reviews
     * @return bool whether somebody who may start Yak asked for changes in a review that was not stored yet
     */
    private function storeReviews(string $slug, string $repoFullName, int $prNumber, string $prUrl, array $reviews, string $botLogin): bool
    {
        $kept = [];
        $hasNew = false;

        foreach ($reviews as $review) {
            $login = (string) data_get($review, 'user.login', '');
            $state = self::STATES[strtolower((string) ($review['state'] ?? ''))] ?? null;

            if ($login === '' || $state === null || $this->isYak($login, $botLogin)) {
                continue;
            }

            $kept[] = (int) $review['id'];
            $author = $this->author($repoFullName, $login, data_get($review, 'user.id'), data_get($review, 'user.type'));

            $stored = PrTeammateReview::query()->updateOrCreate(
                ['pr_url' => $prUrl, 'github_review_id' => (int) $review['id']],
                [
                    'repo' => $slug,
                    'pr_number' => $prNumber,
                    'author_login' => $login,
                    'author_github_id' => $author['id'],
                    'author_permitted' => $author['permitted'],
                    'state' => $state,
                    'body' => (string) ($review['body'] ?? ''),
                    'commit_sha' => isset($review['commit_id']) ? (string) $review['commit_id'] : null,
                    'url' => isset($review['html_url']) ? (string) $review['html_url'] : null,
                    'submitted_at' => isset($review['submitted_at']) ? CarbonImmutable::parse((string) $review['submitted_at']) : null,
                ],
            );
            $hasNew = $hasNew || ($stored->wasRecentlyCreated && $author['permitted'] === true && $state === 'changes_requested');
        }

        PrTeammateReview::query()->where('pr_url', $prUrl)->whereNotIn('github_review_id', $kept)->delete();

        return $hasNew;
    }

    /**
     * @param  list<array<string, mixed>>  $threads
     * @return bool whether somebody who may start Yak opened a thread that was not stored yet
     */
    private function storeThreads(string $slug, string $repoFullName, int $prNumber, string $prUrl, array $threads, string $botLogin): bool
    {
        $kept = [];
        $hasNew = false;

        foreach ($threads as $thread) {
            $comments = $thread['comments'];
            $first = $comments[0] ?? null;

            if ($first === null || $this->isYak($first['author'], $botLogin)) {
                continue;
            }

            $kept[] = $thread['id'];
            $last = $comments[count($comments) - 1];
            $comments = array_map(fn (array $comment): array => [...$comment, ...$this->commentAuthor($repoFullName, $comment['author'], $comment['authorId'], $comment['authorType'])], $comments);
            $firstAuthor = $this->author($repoFullName, $first['author'], $first['authorId'], $first['authorType']);

            $stored = PrTeammateReviewThread::query()->updateOrCreate(
                ['pr_url' => $prUrl, 'github_thread_id' => $thread['id']],
                [
                    'repo' => $slug,
                    'pr_number' => $prNumber,
                    'github_comment_id' => $first['id'],
                    'github_review_id' => $first['reviewId'],
                    'author_login' => $first['author'],
                    'author_github_id' => $firstAuthor['id'],
                    'author_permitted' => $firstAuthor['permitted'],
                    'review_state' => $first['reviewState'],
                    'body' => $first['body'],
                    'file_path' => $thread['path'],
                    'line_number' => $thread['line'],
                    'diff_hunk' => $first['diffHunk'],
                    'url' => $first['url'],
                    'is_resolved' => $thread['isResolved'],
                    'is_outdated' => $thread['isOutdated'],
                    'resolved_by_login' => $thread['isResolved'] ? $thread['resolvedBy'] : null,
                    'comments' => array_map(fn (array $comment): array => [
                        'id' => $comment['id'],
                        'author' => $comment['author'],
                        'authorId' => $comment['authorId'],
                        'authorType' => $comment['authorType'],
                        'authorPermitted' => $comment['authorPermitted'],
                        'body' => $comment['body'],
                        'url' => $comment['url'],
                        'createdAt' => $comment['createdAt'],
                    ], $comments),
                    'commented_at' => $first['createdAt'] === null ? null : CarbonImmutable::parse($first['createdAt']),
                    'last_commented_at' => $last['createdAt'] === null ? null : CarbonImmutable::parse($last['createdAt']),
                ],
            );
            $hasNew = $hasNew || ($stored->wasRecentlyCreated && $firstAuthor['permitted'] === true && ! $thread['isResolved']);
        }

        PrTeammateReviewThread::query()->where('pr_url', $prUrl)->whereNotIn('github_thread_id', $kept)->delete();

        return $hasNew;
    }

    /**
     * @return array{authorId: ?int, authorType: ?string, authorPermitted: ?bool}
     */
    private function commentAuthor(string $repoFullName, string $login, ?int $id, ?string $type): array
    {
        $author = $this->author($repoFullName, $login, $id, $type);

        return ['authorId' => $author['id'], 'authorType' => $author['authorType'], 'authorPermitted' => $author['permitted']];
    }

    /**
     * The numeric id of an author and whether they may start Yak. Asks GitHub when nobody asked lately, which is why
     * only this queued job does it. The verdict is stored for pages, which show it and never start work from it; a
     * failed lookup stores nothing. A bot has no id here, so it never matches a person.
     *
     * @return array{id: ?int, authorType: ?string, permitted: ?bool}
     */
    private function author(string $repoFullName, string $login, mixed $id, mixed $type): array
    {
        $isBot = $type === 'Bot';
        $id = $isBot || ! is_numeric($id) || (int) $id <= 0 ? null : (int) $id;
        $permitted = false;

        if (! $isBot && $id !== null) {
            $user = ['login' => $login, 'id' => $id, 'type' => 'User'];
            $this->allowedPeople->permits($repoFullName, $user);
            $permitted = $this->allowedPeople->knownToPermit($repoFullName, $user);
        }

        return ['id' => $id, 'authorType' => is_string($type) ? $type : null, 'permitted' => $permitted];
    }

    private function isYak(string $login, string $botLogin): bool
    {
        $normalise = fn (string $value): string => strtolower(preg_replace('/\[bot\]$/', '', $value) ?? $value);

        return $botLogin !== '' && $normalise($login) === $normalise($botLogin);
    }
}
