<?php

namespace App\Services\Threads\ExistingWork;

use App\Channels\GitHub\AppService;
use App\Http\Resources\PullRequestThreadHoldData;
use App\Models\Repository;
use App\Models\User;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use App\Services\Repositories\RepositoryPeople;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * The open pull requests and branches a person can start a thread from, read from GitHub with the thread that
 * already works on each of them.
 *
 * @phpstan-import-type ExistingThread from ExistingWorkThreads
 * @phpstan-import-type FetchedData from RemoteRead
 *
 * @phpstan-type OpenPullRequest array{repo: string, number: int, title: string, url: string, branch: string, isDraft: bool, isMine: bool, isFork: bool, author: ?string, failedChecks: int, thread: ?ExistingThread, review?: array{isReviewed: bool, openFindings: int, mustFix: int}}
 * @phpstan-type OpenBranch array{name: string, thread: ?ExistingThread}
 */
class OpenWorkList
{
    /** The newest pull requests and the first branches by name. A search asks GitHub again, so nothing stays out of reach. */
    private const PAGE_SIZE = 100;

    private const MY_PULL_REQUESTS = 30;

    private const MY_PULL_REQUESTS_FRESH_SECONDS = 120;

    private const BY_NUMBER_FRESH_SECONDS = 300;

    private const TIMEOUT_SECONDS = 8;

    /** The queued jobs that ask have 60 seconds: no other personal account is asked after this many. */
    private const PERSONAL_ACCOUNTS_SECONDS = 30;

    private const PULL_REQUEST_FIELDS = 'number title url state isDraft isCrossRepository headRefName author { login }';

    public function __construct(private readonly AppService $github, private readonly ExistingWorkThreads $threads) {}

    /**
     * What GitHub says, without the threads: they depend on who looks, so {@see self::withThreads()} adds them on every
     * request. Runs in a queued job.
     *
     * @param  string  $search  part of a branch name; filters the branches on GitHub
     * @param  int|null  $number  a pull request that has to be in the answer when it is open
     * @return array{defaultBranch: string, pullRequests: list<OpenPullRequest>, branches: list<OpenBranch>, hasMore: bool}
     */
    public function fetchForRepository(Repository $repository, string $search = '', ?int $number = null): array
    {
        [$owner, $name] = explode('/', $repository->github_full_name, 2);

        $data = $this->query(
            'query($owner: String!, $name: String!, $search: String!, $number: Int!, $hasNumber: Boolean!) {
              repository(owner: $owner, name: $name) {
                named: pullRequest(number: $number) @include(if: $hasNumber) { ' . self::PULL_REQUEST_FIELDS . ' }
                pullRequests(states: OPEN, first: ' . self::PAGE_SIZE . ', orderBy: {field: UPDATED_AT, direction: DESC}) { totalCount nodes { ' . self::PULL_REQUEST_FIELDS . ' } }
                refs(refPrefix: "refs/heads/", first: ' . self::PAGE_SIZE . ', query: $search) { totalCount nodes { name associatedPullRequests(states: OPEN, first: 1) { totalCount } } }
              }
            }',
            ['owner' => $owner, 'name' => $name, 'search' => $search, 'number' => $number ?? 0, 'hasNumber' => $number !== null],
            Repository::installationIdFor($repository->github_full_name),
        );

        $found = $data['repository'] ?? throw new RuntimeException("GitHub has no repository {$repository->github_full_name} for Yak.");
        /** @var array<int, array<string, mixed>> $nodes */
        $nodes = [];

        foreach ([...$found['pullRequests']['nodes'] ?? [], $found['named'] ?? null] as $node) {
            if (($node['state'] ?? null) === 'OPEN') {
                $nodes[(int) $node['number']] ??= $node;
            }
        }

        $branches = [];

        foreach ($found['refs']['nodes'] ?? [] as $ref) {
            $name = (string) $ref['name'];

            // A name Yak cannot use is left out: it could not start from it.
            if ($name !== $repository->default_branch && ($ref['associatedPullRequests']['totalCount'] ?? 0) === 0 && ExistingWorkResolver::isSafeBranch($name)) {
                $branches[] = $name;
            }
        }

        $noThreads = ['pullRequests' => [], 'branches' => []];

        return [
            'defaultBranch' => $repository->default_branch,
            'pullRequests' => array_values(array_map(fn (array $node): array => $this->pullRequest(null, $repository->slug, $node, $noThreads), $nodes)),
            'branches' => array_map(fn (string $branch): array => ['name' => $branch, 'thread' => null], $branches),
            'hasMore' => ($found['pullRequests']['totalCount'] ?? 0) > self::PAGE_SIZE || ($found['refs']['totalCount'] ?? 0) > self::PAGE_SIZE,
        ];
    }

    /**
     * The list of {@see self::fetchForRepository()} with the threads that work on each item, as this person sees them.
     *
     * @param  array{defaultBranch: string, pullRequests: list<OpenPullRequest>, branches: list<OpenBranch>, hasMore: bool}  $list
     * @return array{defaultBranch: string, pullRequests: list<OpenPullRequest>, branches: list<OpenBranch>, hasMore: bool}
     */
    public function withThreads(User $viewer, Repository $repository, array $list): array
    {
        $ownHeads = array_column(array_filter($list['pullRequests'], fn (array $pullRequest): bool => ! $pullRequest['isFork']), 'branch');
        $threads = $this->threads->find($viewer, $repository->slug, array_column($list['pullRequests'], 'number'), [...array_column($list['branches'], 'name'), ...$ownHeads]);

        return [
            ...$list,
            'pullRequests' => array_map(fn (array $pullRequest): array => [...$pullRequest, 'isMine' => $pullRequest['author'] !== null && strcasecmp($pullRequest['author'], (string) $viewer->github_login) === 0, 'thread' => $threads['pullRequests'][$pullRequest['number']] ?? ($pullRequest['isFork'] ? null : $threads['branches'][$pullRequest['branch']] ?? null)], $list['pullRequests']),
            'branches' => array_map(fn (array $branch): array => [...$branch, 'thread' => $threads['branches'][$branch['name']] ?? null], $list['branches']),
        ];
    }

    /**
     * The person's own open pull requests in the repositories Yak knows, the newest first, as GitHub says: without
     * threads, see {@see self::mineWithThreads()}. Empty without a linked GitHub account. Runs in a queued job.
     *
     * @return list<OpenPullRequest>
     */
    public function fetchMine(User $viewer): array
    {
        $login = (string) $viewer->github_login;
        // A teammate's personal account that the person cannot open holds nothing of theirs, so it is not asked.
        $repositories = $this->repositories()->filter(fn (Repository $repository): bool => $repository->github_installation_id === null || app(RepositoryPeople::class)->canSeeSlug($viewer, $repository->slug));

        if (! $this->canHavePullRequests($viewer, $repositories)) {
            return [];
        }

        $mine = $this->perInstallation($repositories, fn (Collection $group, int $installationId): array => $this->mineIn($group, $installationId, $viewer, $login));
        usort($mine, fn (array $first, array $second): int => strcmp($second['updatedAt'], $first['updatedAt']));

        return array_column(array_slice($mine, 0, self::MY_PULL_REQUESTS), 'pullRequest');
    }

    /**
     * @param  Collection<string, Repository>  $repositories  all in one installation
     * @return list<array{updatedAt: string, pullRequest: OpenPullRequest}>
     */
    private function mineIn(Collection $repositories, int $installationId, User $viewer, string $login): array
    {
        $owners = $repositories->keys()->map(fn (string $fullName): string => 'user:' . explode('/', $fullName)[0])->unique()->implode(' ');

        $data = $this->query(
            'query($search: String!) {
              search(type: ISSUE, first: 30, query: $search) {
                nodes { ... on PullRequest {
                  ' . self::PULL_REQUEST_FIELDS . '
                  updatedAt
                  repository { nameWithOwner }
                  commits(last: 1) { nodes { commit { statusCheckRollup { contexts(first: 100) { nodes {
                    __typename ... on CheckRun { conclusion } ... on StatusContext { state }
                  } } } } } }
                } }
              }
            }',
            ['search' => "is:pr is:open archived:false sort:updated-desc author:{$login} {$owners}"],
            $installationId,
        );

        $mine = [];

        foreach ((array) ($data['search']['nodes'] ?? []) as $node) {
            $repository = $repositories->get(strtolower($node['repository']['nameWithOwner'] ?? ''));

            if ($repository === null || $node['isCrossRepository']) {
                continue;
            }

            $mine[] = ['updatedAt' => (string) ($node['updatedAt'] ?? ''), 'pullRequest' => $this->pullRequest($viewer, $repository->slug, $node, ['pullRequests' => [], 'branches' => []])];

            if (count($mine) === self::MY_PULL_REQUESTS) {
                break;
            }
        }

        return $mine;
    }

    /**
     * The person's open pull requests as {@see RemoteRead} has them: what a queued job read last, with the threads of
     * now. Nothing here waits on GitHub.
     *
     * @return array{state: 'loading'|'ready'|'refreshing'|'unreachable', data: list<OpenPullRequest>|null, updatedAt: ?string, error: ?string}
     */
    public function readMine(User $viewer, bool $isRetry = false): array
    {
        $viewerId = $viewer->id;
        $key = "my-pull-requests:{$viewerId}:" . strtolower((string) $viewer->github_login);
        $fetch = static fn (): array => app(self::class)->fetchMine(User::query()->findOrFail($viewerId));
        $audience = RemoteAudience::forUser($viewer, ['myPullRequests']);
        $fetched = RemoteRead::read($key, self::MY_PULL_REQUESTS_FRESH_SECONDS, $fetch, $audience);

        if ($isRetry && $fetched['state'] === 'unreachable') {
            RemoteRead::retry($key, $fetched);
            $fetched = RemoteRead::read($key, self::MY_PULL_REQUESTS_FRESH_SECONDS, $fetch, $audience);
        }

        return [...$fetched, 'data' => $fetched['data'] === null ? null : $this->mineWithThreads($viewer, $fetched['data'])];
    }

    /**
     * The open pull requests numbered `$number` in every active repository, in one GraphQL call, so the palette can
     * offer a thread for a pull request Yak has never worked on. Forks are left out: a thread cannot continue one.
     * Runs in a queued job.
     *
     * @return list<OpenPullRequest>
     */
    public function fetchByNumber(int $number): array
    {
        return $this->perInstallation($this->repositories(), fn (Collection $group, int $installationId): array => $this->numberedIn($group->values(), $installationId, $number));
    }

    /**
     * Asks once for each installation, because its token sees nothing of another account and GitHub refuses a search that
     * names an account the token cannot see. The company comes first, and a personal account that is slow or no longer
     * answers does not hide it.
     *
     * @template TFound
     *
     * @param  Collection<string, Repository>  $repositories
     * @param  Closure(Collection<string, Repository>, int): list<TFound>  $ask
     * @return list<TFound>
     */
    private function perInstallation(Collection $repositories, Closure $ask): array
    {
        $found = [];
        $startedAt = now();
        $groups = $repositories->groupBy(fn (Repository $repository): string => (string) $repository->github_installation_id, preserveKeys: true)->sortKeys();

        foreach ($groups as $personalId => $group) {
            if ($personalId && $startedAt->diffInSeconds(now()) >= self::PERSONAL_ACCOUNTS_SECONDS) {
                Log::warning('Personal GitHub accounts answer too slowly to list all open pull requests', ['installation' => $personalId]);

                break;
            }

            try {
                $found = [...$found, ...$ask($group, (int) ($personalId ?: config('yak.channels.github.installation_id')))];
            } catch (Throwable $exception) {
                if (! $personalId) {
                    throw $exception;
                }

                Log::warning('Could not list the open pull requests of a personal GitHub account', ['installation' => $personalId, 'error' => $exception->getMessage()]);
            }
        }

        return $found;
    }

    /**
     * @param  Collection<int, Repository>  $repositories  all in one installation
     * @return list<OpenPullRequest>
     */
    private function numberedIn(Collection $repositories, int $installationId, int $number): array
    {
        $declarations = [];
        $fields = [];
        $variables = ['number' => $number];

        foreach ($repositories as $index => $repository) {
            [$variables["owner{$index}"], $variables["name{$index}"]] = explode('/', $repository->github_full_name, 2);
            $declarations[] = "\$owner{$index}: String!, \$name{$index}: String!";
            $fields[] = "r{$index}: repository(owner: \$owner{$index}, name: \$name{$index}) { pullRequest(number: \$number) { " . self::PULL_REQUEST_FIELDS . ' } }';
        }

        $data = $this->query('query($number: Int!, ' . implode(', ', $declarations) . ') { ' . implode(' ', $fields) . ' }', $variables, $installationId);
        $noThreads = ['pullRequests' => [], 'branches' => []];
        $found = [];

        foreach ($repositories as $index => $repository) {
            $node = $data["r{$index}"]['pullRequest'] ?? null;

            if (is_array($node) && $node['state'] === 'OPEN' && ! $node['isCrossRepository']) {
                $found[] = $this->pullRequest(null, $repository->slug, $node, $noThreads);
            }
        }

        return $found;
    }

    /**
     * {@see self::fetchByNumber()} from the cache; a queued job asks GitHub when it is missing or old.
     *
     * @return FetchedData
     */
    public function readByNumber(User $viewer, int $number): array
    {
        return RemoteRead::read(
            "open-pull-requests-numbered:{$number}",
            self::BY_NUMBER_FRESH_SECONDS,
            static fn (): array => app(self::class)->fetchByNumber($number),
            RemoteAudience::forUser($viewer, ['paletteSearch']),
        );
    }

    /**
     * What {@see self::fetchMine()} read, limited to the repositories Yak has now and with the threads of now, because
     * they decide what the person may see.
     *
     * @param  list<OpenPullRequest>  $pullRequests
     * @return list<OpenPullRequest>
     */
    public function mineWithThreads(User $viewer, array $pullRequests): array
    {
        $slugs = $this->repositories()->pluck('slug')->all();

        return $this->attachThreads($viewer, array_values(array_filter($pullRequests, fn (array $pullRequest): bool => in_array($pullRequest['repo'], $slugs, true))));
    }

    /**
     * @return Collection<string, Repository> by lower-case GitHub name
     */
    private function repositories(): Collection
    {
        return Repository::selectable()->where('is_active', true)->get()
            ->toBase()
            ->keyBy(fn (Repository $repository): string => strtolower($repository->github_full_name));
    }

    /**
     * @param  Collection<string, Repository>  $repositories
     */
    private function canHavePullRequests(User $viewer, Collection $repositories): bool
    {
        return preg_match('/^[A-Za-z0-9-]+$/', (string) $viewer->github_login) === 1 && $repositories->isNotEmpty();
    }

    /**
     * @param  list<OpenPullRequest>  $pullRequests  none of them from a fork
     * @return list<OpenPullRequest>
     */
    private function attachThreads(User $viewer, array $pullRequests): array
    {
        return array_map(function (array $pullRequest) use ($viewer): array {
            $threads = $this->threads->find($viewer, $pullRequest['repo'], [$pullRequest['number']], [$pullRequest['branch']]);

            $attached = [...$pullRequest, 'thread' => $threads['pullRequests'][$pullRequest['number']] ?? $threads['branches'][$pullRequest['branch']] ?? null];

            return [...$attached, 'review' => PullRequestThreadHoldData::reviewOf($pullRequest['url'])];
        }, $pullRequests);
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array{pullRequests: array<int, ExistingThread>, branches: array<string, ExistingThread>}  $threads
     * @return OpenPullRequest
     */
    private function pullRequest(?User $viewer, string $slug, array $node, array $threads): array
    {
        $author = $node['author']['login'] ?? null;
        $checks = $node['commits']['nodes'][0]['commit']['statusCheckRollup']['contexts']['nodes'] ?? [];

        return [
            'repo' => $slug,
            'number' => (int) $node['number'],
            'title' => (string) $node['title'],
            'url' => (string) $node['url'],
            'branch' => (string) $node['headRefName'],
            'isDraft' => (bool) $node['isDraft'],
            'isMine' => $viewer !== null && $author !== null && strcasecmp($author, (string) $viewer->github_login) === 0,
            'isFork' => (bool) $node['isCrossRepository'],
            'author' => $author,
            'failedChecks' => count(array_filter($checks, fn (array $check): bool => in_array($check['conclusion'] ?? $check['state'] ?? null, ['FAILURE', 'ERROR', 'TIMED_OUT', 'STARTUP_FAILURE'], true))),
            'thread' => $threads['pullRequests'][(int) $node['number']] ?? ($node['isCrossRepository'] ? null : $threads['branches'][$node['headRefName']] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    private function query(string $query, array $variables, int $installationId): array
    {
        $response = $this->github->installationClient($installationId, isTimeBounded: true)
            ->timeout(self::TIMEOUT_SECONDS)
            ->post('https://api.github.com/graphql', ['query' => $query, 'variables' => $variables])
            ->throw();

        // A pull request number that does not exist comes back as an error beside the rest of the data.
        $errors = array_filter((array) $response->json('errors'), fn (mixed $error): bool => ($error['type'] ?? null) !== 'NOT_FOUND');

        if ($errors !== [] || ! is_array($response->json('data'))) {
            throw new RuntimeException('GitHub GraphQL returned errors: ' . (reset($errors)['message'] ?? 'no data'));
        }

        return $response->json('data');
    }
}
