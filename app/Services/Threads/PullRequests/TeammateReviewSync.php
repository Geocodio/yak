<?php

namespace App\Services\Threads\PullRequests;

use App\Channels\GitHub\AppService;
use App\Models\PrTeammateReview;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Models\ThreadRepository;
use App\Services\Threads\Reviews\ReviewAddressFlow;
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

    public function __construct(private readonly AppService $github) {}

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

        $this->storeReviews($slug, $prNumber, $prUrl, $reviews, $botLogin);
        $this->storeThreads($slug, $prNumber, $prUrl, $threads, $botLogin);

        ThreadPageRevision::bumpForPullRequest($prUrl);
        rescue(fn () => app(ReviewAddressFlow::class)->teammatesChanged($prUrl));
    }

    /**
     * @param  array<int, array<string, mixed>>  $reviews
     */
    private function storeReviews(string $slug, int $prNumber, string $prUrl, array $reviews, string $botLogin): void
    {
        $kept = [];

        foreach ($reviews as $review) {
            $login = (string) data_get($review, 'user.login', '');
            $state = self::STATES[strtolower((string) ($review['state'] ?? ''))] ?? null;

            if ($login === '' || $state === null || $this->isYak($login, $botLogin)) {
                continue;
            }

            $kept[] = (int) $review['id'];

            PrTeammateReview::query()->updateOrCreate(
                ['pr_url' => $prUrl, 'github_review_id' => (int) $review['id']],
                [
                    'repo' => $slug,
                    'pr_number' => $prNumber,
                    'author_login' => $login,
                    'state' => $state,
                    'body' => (string) ($review['body'] ?? ''),
                    'commit_sha' => isset($review['commit_id']) ? (string) $review['commit_id'] : null,
                    'url' => isset($review['html_url']) ? (string) $review['html_url'] : null,
                    'submitted_at' => isset($review['submitted_at']) ? CarbonImmutable::parse((string) $review['submitted_at']) : null,
                ],
            );
        }

        PrTeammateReview::query()->where('pr_url', $prUrl)->whereNotIn('github_review_id', $kept)->delete();
    }

    /**
     * @param  list<array<string, mixed>>  $threads
     */
    private function storeThreads(string $slug, int $prNumber, string $prUrl, array $threads, string $botLogin): void
    {
        $kept = [];

        foreach ($threads as $thread) {
            $comments = $thread['comments'];
            $first = $comments[0] ?? null;

            if ($first === null || $this->isYak($first['author'], $botLogin)) {
                continue;
            }

            $kept[] = $thread['id'];
            $last = $comments[count($comments) - 1];

            PrTeammateReviewThread::query()->updateOrCreate(
                ['pr_url' => $prUrl, 'github_thread_id' => $thread['id']],
                [
                    'repo' => $slug,
                    'pr_number' => $prNumber,
                    'github_comment_id' => $first['id'],
                    'github_review_id' => $first['reviewId'],
                    'author_login' => $first['author'],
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
                        'body' => $comment['body'],
                        'url' => $comment['url'],
                        'createdAt' => $comment['createdAt'],
                    ], $comments),
                    'commented_at' => $first['createdAt'] === null ? null : CarbonImmutable::parse($first['createdAt']),
                    'last_commented_at' => $last['createdAt'] === null ? null : CarbonImmutable::parse($last['createdAt']),
                ],
            );
        }

        PrTeammateReviewThread::query()->where('pr_url', $prUrl)->whereNotIn('github_thread_id', $kept)->delete();
    }

    private function isYak(string $login, string $botLogin): bool
    {
        $normalise = fn (string $value): string => strtolower(preg_replace('/\[bot\]$/', '', $value) ?? $value);

        return $botLogin !== '' && $normalise($login) === $normalise($botLogin);
    }
}
