<?php

namespace App\Services\Reviews;

use App\Channels\GitHub\GitHubReviewsAsPerson;
use App\Events\PullRequestsChanged;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Models\ReviewDraft;
use App\Models\ReviewDraftComment;
use App\Models\User;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use Illuminate\Support\Facades\DB;

/**
 * How many comments of a review a person did not send yet, for the reviews list: their pending review on GitHub and what
 * waits in Yak. The records keep one number per person, and each person only ever gets their own.
 *
 * @phpstan-import-type ReviewedPullRequest from GitHubReviewsAsPerson
 */
final class UnsentComments
{
    private const FRESH_SECONDS = 60;

    /** After a delivery of GitHub, which can mean that somebody sent their review there. */
    private const FRESH_SECONDS_AFTER_NEWS = 5;

    public function __construct(private readonly GitHubReviewsAsPerson $github) {}

    /**
     * Counts one draft again.
     *
     * @param  list<string>|null  $pendingIds  the pending comments on GitHub, when the caller just read them
     */
    public static function count(User $user, Repository $repository, int $number, ?array $pendingIds = null): void
    {
        $pendingIds ??= self::pendingIds(ReviewReads::knownPull($user, $repository, $number));
        self::store($user, $repository->slug, $number, self::total(ReviewDrafts::find($user, $repository, $number), $pendingIds));
    }

    /**
     * Reads the pending reviews of a person in a job, because GitHub tells nobody when somebody changes one there.
     *
     * @param  int|null  $pullRequestId  the one pull request that there is news about; null reads all open ones
     */
    public static function read(User $user, bool $hasNews = false, ?int $pullRequestId = null): void
    {
        $userId = $user->id;
        $key = "unsent-comments:{$userId}" . ($pullRequestId === null ? '' : ":{$pullRequestId}");

        RemoteRead::read($key, $hasNews ? self::FRESH_SECONDS_AFTER_NEWS : self::FRESH_SECONDS, static function () use ($userId, $pullRequestId): bool {
            app(self::class)->countAll(User::query()->findOrFail($userId), $pullRequestId);

            return true;
        }, RemoteAudience::nobody());
    }

    /**
     * @param  ReviewedPullRequest|null  $pull
     * @return list<string>
     */
    public static function pendingIds(?array $pull): array
    {
        return array_column(array_filter(array_merge(...array_column($pull['threads'] ?? [], 'comments')), fn (array $comment): bool => $comment['isPending']), 'id');
    }

    private function countAll(User $user, ?int $pullRequestId): void
    {
        $open = ReviewQueue::open($user);
        $open = $pullRequestId === null ? $open : $open->where('id', $pullRequestId)->values();
        $repositories = Repository::query()->withoutGlobalScopes()->whereIn('slug', $open->pluck('repo')->unique())->get()->keyBy('slug');
        $drafts = ReviewDraft::query()->with('comments')->where('user_id', $user->id)->get()->keyBy(fn (ReviewDraft $draft): string => "{$draft->repository_id}#{$draft->number}");
        $numbers = [];

        foreach ($open as $pullRequest) {
            $repository = $repositories->get($pullRequest->repo);

            if ($repository !== null) {
                $numbers[$repository->github_full_name][] = $pullRequest->number;
            }
        }

        $pending = $this->github->pendingComments($user, $numbers);

        foreach ($open as $pullRequest) {
            $repository = $repositories->get($pullRequest->repo);
            $ids = $repository === null ? null : ($pending[$repository->github_full_name][$pullRequest->number] ?? null);

            // GitHub did not show this one, so the last number stays.
            if ($repository !== null && $ids !== null) {
                self::store($user, $pullRequest->repo, $pullRequest->number, self::total($drafts["{$repository->id}#{$pullRequest->number}"] ?? null, $ids));
            }
        }
    }

    /**
     * @param  list<string>  $pendingIds
     */
    private static function total(?ReviewDraft $draft, array $pendingIds): int
    {
        $rows = $draft === null ? collect() : $draft->comments;
        $deleted = $rows->whereIn('state', [ReviewDraftComment::DELETING, ReviewDraftComment::DELETED])->pluck('github_node_id')->all();

        return count(array_diff($pendingIds, $deleted)) + $rows->whereNull('github_node_id')->count();
    }

    private static function store(User $user, string $slug, int $number, int $count): void
    {
        $login = PullRequest::login($user->github_login);

        if ($login === '') {
            return;
        }

        // Two people can write a review of the same pull request at the same moment.
        $isChanged = DB::transaction(function () use ($login, $slug, $number, $count): bool {
            $pullRequest = PullRequest::query()->withoutGlobalScopes()->where('repo', $slug)->where('number', $number)->lockForUpdate()->first();
            $counts = $pullRequest->unsent_comments ?? [];

            if ($pullRequest === null || ($counts[$login] ?? 0) === $count) {
                return false;
            }

            $counts = array_filter([...$counts, $login => $count]);
            $pullRequest->update(['unsent_comments' => $counts === [] ? null : $counts]);

            return true;
        });

        if ($isChanged) {
            rescue(fn () => PullRequestsChanged::dispatch($user->id, ['reviewList']));
        }
    }
}
