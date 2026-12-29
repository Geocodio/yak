<?php

namespace App\Services\Reviews;

use App\Models\Repository;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Repositories\RepositoryPeople;
use Illuminate\Support\Collection;

/**
 * Who can review a pull request, how many reviews wait for each of them, and which pull request comes next. Read from what
 * Yak stores, so no page waits on GitHub.
 *
 * shortcut: it knows the pull requests that a thread holds; read the records of the reviews list once that list exists.
 */
final class ReviewQueue
{
    /**
     * The people who can open the repository and have linked GitHub, the ones who know the code best first.
     *
     * @param  list<string>  $without  logins that cannot review it, such as the author
     * @return list<array{login: string, name: string, avatarUrl: ?string, recentCommits: int, waitingReviews: int}>
     */
    public static function reviewers(User $viewer, Repository $repository, array $without): array
    {
        $commits = ReviewReads::recentCommits($viewer, $repository);
        $waiting = array_count_values(self::openRequests()->flatMap(fn (ThreadRepository $row): array => $row->pull_request_requested_reviewers ?? [])->all());
        $people = User::query()->whereNotNull('github_login')->whereNotIn('github_login', $without);
        app(RepositoryPeople::class)->scopePeople($people, $repository);

        return array_values($people->orderBy('name')->get()
            ->map(fn (User $person): array => [
                'login' => (string) $person->github_login,
                'name' => $person->name,
                'avatarUrl' => $person->profilePhotoUrl(),
                'recentCommits' => $commits[strtolower((string) $person->github_login)] ?? 0,
                'waitingReviews' => $waiting[strtolower((string) $person->github_login)] ?? 0,
            ])
            ->sortBy([['recentCommits', 'desc'], ['waitingReviews', 'asc']])
            ->all());
    }

    /**
     * The pull request that waits longest for this person, besides the one on screen.
     *
     * @return array{title: string, repo: string, number: int, url: string}|null
     */
    public static function next(User $viewer, Repository $repository, int $number): ?array
    {
        $login = strtolower((string) $viewer->github_login);
        $row = $login === '' ? null : self::openRequests()
            ->filter(fn (ThreadRepository $row): bool => in_array($login, $row->pull_request_requested_reviewers ?? [], true)
                && ($row->repo !== $repository->slug || $row->pull_request_number !== $number)
                && app(RepositoryPeople::class)->canSeeSlug($viewer, $row->repo))
            ->sortBy('pull_request_review_requested_at')
            ->first();

        return $row === null ? null : [
            'title' => (string) $row->pull_request_title,
            'repo' => $row->shortName(),
            'number' => (int) $row->pull_request_number,
            'url' => route('reviews.show', [$row->repo, $row->pull_request_number], absolute: false),
        ];
    }

    /**
     * @return Collection<int, ThreadRepository>
     */
    private static function openRequests(): Collection
    {
        return ThreadRepository::query()->openPullRequests()->whereNotNull('pull_request_requested_reviewers')
            ->get(['id', 'repo', 'pull_request_number', 'pull_request_title', 'pull_request_requested_reviewers', 'pull_request_review_requested_at'])
            ->unique(fn (ThreadRepository $row): string => "{$row->repo}#{$row->pull_request_number}")
            ->values();
    }
}
