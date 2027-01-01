<?php

namespace App\Services\Reviews;

use App\Channels\GitHub\AppService;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Models\User;
use App\Services\Repositories\RepositoryPeople;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Who can review a pull request, how many reviews wait for each of them, and which pull request comes next. Read from the
 * records of the reviews list, so no page waits on GitHub.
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
        $people = User::query()->whereNotNull('github_login')->whereNotIn('github_login', $without);
        app(RepositoryPeople::class)->scopePeople($people, $repository);
        $people = $people->orderBy('name')->get();
        app(RepositoryPeople::class)->readPermissions($people);
        $open = self::openByPerson();

        return array_values($people
            ->map(fn (User $person): array => [
                'login' => (string) $person->github_login,
                'name' => $person->name,
                'avatarUrl' => $person->profilePhotoUrl(),
                'recentCommits' => $commits[strtolower((string) $person->github_login)] ?? 0,
                'waitingReviews' => self::waitingFor($person, $open[PullRequest::login($person->github_login)] ?? collect())->count(),
            ])
            ->sortBy([['recentCommits', 'desc'], ['waitingReviews', 'asc']])
            ->all());
    }

    /**
     * The open pull requests that can wait for a person, by login: they are asked, assigned or have reviewed it.
     *
     * @return array<string, Collection<int, PullRequest>>
     */
    private static function openByPerson(): array
    {
        $open = [];

        foreach (PullRequest::query()->withoutGlobalScopes()->open()->get() as $pullRequest) {
            foreach (array_unique([...$pullRequest->requested_reviewers ?? [], ...$pullRequest->assignees ?? [], ...array_keys($pullRequest->reviews ?? [])]) as $login) {
                ($open[$login] ??= collect())->push($pullRequest);
            }
        }

        return $open;
    }

    /**
     * The pull request that waits longest for this person, besides the one on screen.
     *
     * @return array{title: string, repo: string, number: int, url: string}|null
     */
    public static function next(User $viewer, Repository $repository, int $number): ?array
    {
        $next = self::waitingFor($viewer)->first(fn (PullRequest $pullRequest): bool => $pullRequest->repo !== $repository->slug || $pullRequest->number !== $number);

        return $next === null ? null : [
            'title' => $next->title,
            'repo' => Str::afterLast($next->repo, '/'),
            'number' => $next->number,
            'url' => route('reviews.show', [$next->repo, $next->number], absolute: false),
        ];
    }

    /**
     * What waits for a person's review, the longest first: the "For me" view, the number in the sidebar, the next one to
     * review and how busy a reviewer is all come from here.
     *
     * @param  Collection<int, PullRequest>|null  $open  the ones that can wait for this person, for a caller that asks for many people
     * @return Collection<int, PullRequest>
     */
    public static function waitingFor(User $person, ?Collection $open = null): Collection
    {
        // shortcut: reads every open pull request on each page; store the waiting logins in a table once there are thousands.
        $open = $person->hasLinkedGitHub() ? ($open ?? self::open($person)) : collect();

        if ($open->isEmpty()) {
            return collect();
        }

        $login = PullRequest::login($person->github_login);
        $bot = self::bot();

        return $open
            ->filter(fn (PullRequest $pullRequest): bool => $pullRequest->isWaitingFor($login, $bot) && app(RepositoryPeople::class)->canSeeSlug($person, $pullRequest->repo))
            ->values();
    }

    /**
     * The open pull requests of the repositories that the person can open, the oldest first.
     *
     * @return Collection<int, PullRequest>
     */
    public static function open(User $person): Collection
    {
        $query = PullRequest::query()->withoutGlobalScopes()->open();
        app(RepositoryPeople::class)->scopeSlugColumn($query, 'pull_requests.repo', $person);

        return $query->orderBy('opened_at')->orderBy('id')->get();
    }

    /** The login under which Yak opens pull requests. */
    public static function bot(): string
    {
        return PullRequest::login(app(AppService::class)->knownAppBotLogin());
    }
}
