<?php

namespace App\Services\Threads\ExistingWork;

use App\Channels\GitHub\AppService;
use App\Models\Repository;
use App\Models\User;
use RuntimeException;

/**
 * The open pull requests and branches a person can start a thread from, read from GitHub with the thread that
 * already works on each of them.
 *
 * @phpstan-import-type ExistingThread from ExistingWorkThreads
 *
 * @phpstan-type OpenPullRequest array{repo: string, number: int, title: string, url: string, branch: string, isDraft: bool, isMine: bool, isFork: bool, author: ?string, failedChecks: int, thread: ?ExistingThread}
 * @phpstan-type OpenBranch array{name: string, thread: ?ExistingThread}
 */
class OpenWorkList
{
    /** The newest pull requests and the first branches by name. A search asks GitHub again, so nothing stays out of reach. */
    private const PAGE_SIZE = 100;

    private const MY_PULL_REQUESTS = 5;

    private const TIMEOUT_SECONDS = 8;

    private const PULL_REQUEST_FIELDS = 'number title url state isDraft isCrossRepository headRefName author { login }';

    public function __construct(private readonly AppService $github, private readonly ExistingWorkThreads $threads) {}

    /**
     * @param  string  $search  part of a branch name; filters the branches on GitHub
     * @param  int|null  $number  a pull request that has to be in the answer when it is open
     * @return array{defaultBranch: string, pullRequests: list<OpenPullRequest>, branches: list<OpenBranch>, hasMore: bool}
     */
    public function forRepository(User $viewer, Repository $repository, string $search = '', ?int $number = null): array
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

        $ownHeads = array_column(array_filter($nodes, fn (array $node): bool => ! $node['isCrossRepository']), 'headRefName');
        $threads = $this->threads->find($viewer, $repository->slug, array_keys($nodes), [...$branches, ...$ownHeads]);

        return [
            'defaultBranch' => $repository->default_branch,
            'pullRequests' => array_values(array_map(fn (array $node): array => $this->pullRequest($viewer, $repository->slug, $node, $threads), $nodes)),
            'branches' => array_map(fn (string $branch): array => ['name' => $branch, 'thread' => $threads['branches'][$branch] ?? null], $branches),
            'hasMore' => ($found['pullRequests']['totalCount'] ?? 0) > self::PAGE_SIZE || ($found['refs']['totalCount'] ?? 0) > self::PAGE_SIZE,
        ];
    }

    /**
     * The person's own open pull requests in the repositories Yak knows, the newest first. Empty without a linked
     * GitHub account.
     *
     * @return list<OpenPullRequest>
     */
    public function mine(User $viewer): array
    {
        $login = (string) $viewer->github_login;
        $repositories = Repository::selectable()->where('is_active', true)->get()
            ->keyBy(fn (Repository $repository): string => strtolower($repository->github_full_name));

        if (preg_match('/^[A-Za-z0-9-]+$/', $login) !== 1 || $repositories->isEmpty()) {
            return [];
        }

        $owners = $repositories->keys()->map(fn (string $fullName): string => 'user:' . explode('/', $fullName)[0])->unique()->implode(' ');

        $data = $this->query(
            'query($search: String!) {
              search(type: ISSUE, first: 30, query: $search) {
                nodes { ... on PullRequest {
                  ' . self::PULL_REQUEST_FIELDS . '
                  repository { nameWithOwner }
                  commits(last: 1) { nodes { commit { statusCheckRollup { contexts(first: 100) { nodes {
                    __typename ... on CheckRun { conclusion } ... on StatusContext { state }
                  } } } } } }
                } }
              }
            }',
            ['search' => "is:pr is:open archived:false sort:updated-desc author:{$login} {$owners}"],
        );

        $mine = [];

        foreach ((array) ($data['search']['nodes'] ?? []) as $node) {
            $repository = $repositories->get(strtolower($node['repository']['nameWithOwner'] ?? ''));

            if ($repository === null || $node['isCrossRepository']) {
                continue;
            }

            $mine[] = $this->pullRequest($viewer, $repository->slug, $node, $this->threads->find($viewer, $repository->slug, [(int) $node['number']], [(string) $node['headRefName']]));

            if (count($mine) === self::MY_PULL_REQUESTS) {
                break;
            }
        }

        return $mine;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array{pullRequests: array<int, ExistingThread>, branches: array<string, ExistingThread>}  $threads
     * @return OpenPullRequest
     */
    private function pullRequest(User $viewer, string $slug, array $node, array $threads): array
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
            'isMine' => $author !== null && strcasecmp($author, (string) $viewer->github_login) === 0,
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
    private function query(string $query, array $variables): array
    {
        $response = $this->github->installationClient((int) config('yak.channels.github.installation_id'), isTimeBounded: true)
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
