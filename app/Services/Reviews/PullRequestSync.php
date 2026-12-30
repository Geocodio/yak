<?php

namespace App\Services\Reviews;

use App\Channels\GitHub\AppService;
use App\Events\PullRequestsChanged;
use App\Jobs\Reviews\SyncPullRequestJob;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Models\User;
use App\Services\Repositories\RepositoryPeople;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * Keeps the `pull_requests` table in step with GitHub. A webhook only says which pull request changed: its facts are
 * read from GitHub here, so a late or repeated delivery cannot bring back an older state. Calls GitHub, so only queued
 * jobs use it.
 */
class PullRequestSync
{
    private const string FIELDS = 'number title url state isDraft isCrossRepository headRefName headRefOid baseRefName additions deletions changedFiles body createdAt updatedAt
        author { login }
        commits(last: 1) { totalCount nodes { commit { statusCheckRollup { state } } } }
        reviewRequests(first: 50) { nodes { requestedReviewer { ... on User { login } ... on Mannequin { login } ... on Team { slug } } } }
        assignees(first: 20) { nodes { login } }
        reviews(last: 100) { nodes { state submittedAt commit { oid } author { login ... on User { name } } } }';

    public function __construct(private readonly AppService $github) {}

    public static function failedKey(Repository $repository): string
    {
        return "pull-requests:failed:{$repository->id}";
    }

    public function syncRepository(Repository $repository): void
    {
        $open = [];
        $cursor = null;
        $changed = false;
        // Only one that was open before the read can have left it: a webhook may store a new one while the pages load.
        $before = PullRequest::query()->open()->where('repo', $repository->slug)->pluck('number')->all();

        do {
            $page = $this->query($repository, 'pullRequests(states: OPEN, first: 50, after: $cursor) { pageInfo { hasNextPage endCursor } nodes { ' . self::FIELDS . ' } }', '$cursor: String', ['cursor' => $cursor])['pullRequests'];

            foreach ($page['nodes'] as $node) {
                $open[] = (int) $node['number'];
                $changed = $this->store($repository, $node) || $changed;
            }

            $cursor = $page['pageInfo']['endCursor'];
        } while ($page['pageInfo']['hasNextPage']);

        // One that is no longer listed was closed or merged while Yak did not hear of it.
        $changed = PullRequest::query()->open()->where('repo', $repository->slug)->whereIn('number', array_diff($before, $open))->update(['state' => 'closed']) > 0 || $changed;

        $isFirst = $repository->pull_requests_synced_at === null;
        Repository::query()->withoutVisibilityScope()->whereKey($repository->id)->toBase()->update(['pull_requests_synced_at' => now()]);
        Cache::forget(self::failedKey($repository));

        if ($changed || $isFirst) {
            $this->tellPeople($repository);
        }
    }

    public function sync(Repository $repository, int $number): void
    {
        $node = $this->query($repository, 'pullRequest(number: $number) { ' . self::FIELDS . ' }', '$number: Int!', ['number' => $number])['pullRequest'];

        if (is_array($node) && $this->store($repository, $node)) {
            $this->tellPeople($repository);
        }
    }

    /**
     * Reads a pull request again right after somebody changed it from Yak, so the list and the number do not wait for a
     * delivery of GitHub. For a job.
     */
    public static function syncNow(Repository $repository, int $number): void
    {
        try {
            app(self::class)->sync($repository, $number);
        } catch (Throwable) {
            // What the person did worked. Only the list is late, and the job tries again.
            SyncPullRequestJob::dispatch($repository->id, $number);
        }
    }

    /** Queues a read when the list does not know the commit that somebody looked at. */
    public static function followHead(Repository $repository, int $number, string $headSha): void
    {
        if (PullRequest::query()->withoutGlobalScopes()->where('repo', $repository->slug)->where('number', $number)->value('head_sha') !== $headSha) {
            SyncPullRequestJob::dispatch($repository->id, $number);
        }
    }

    /**
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    private function query(Repository $repository, string $selection, string $declared, array $variables): array
    {
        [$owner, $name] = explode('/', $repository->github_full_name, 2) + [1 => ''];
        $installationId = Repository::installationIdFor($repository->github_full_name, (int) config('yak.channels.github.installation_id'));
        $response = $this->github->installationClient($installationId)->post('https://api.github.com/graphql', [
            'query' => "query(\$owner: String!, \$name: String!, {$declared}) { repository(owner: \$owner, name: \$name) { {$selection} } }",
            'variables' => ['owner' => $owner, 'name' => $name, ...$variables],
        ])->throw();
        $data = $response->json('data.repository');
        // GitHub names a reviewer that it does not show, such as a secret team, and answers the rest.
        $errors = array_filter((array) $response->json('errors'), fn (array $error): bool => last($error['path'] ?? []) !== 'requestedReviewer');

        if (! is_array($data) || $errors !== []) {
            throw new RuntimeException("GitHub did not list the pull requests of {$repository->github_full_name}: " . (reset($errors)['message'] ?? 'no answer'));
        }

        return $data;
    }

    /**
     * Stores one pull request and says whether anything that a list shows changed. Forks are not supported.
     *
     * @param  array<string, mixed>  $node
     */
    private function store(Repository $repository, array $node): bool
    {
        if ($node['isCrossRepository']) {
            return false;
        }

        $pullRequest = PullRequest::query()->firstOrNew(['repo' => $repository->slug, 'number' => (int) $node['number']]);
        // A slower read can answer after a newer one was stored, and must not reopen or rewind the pull request.
        if ($pullRequest->github_updated_at?->greaterThan($node['updatedAt'])) {
            return false;
        }

        $commits = (int) data_get($node, 'commits.totalCount', 0);

        $pullRequest->fill([
            'title' => mb_substr((string) $node['title'], 0, 1024),
            'url' => $node['url'],
            'author_login' => PullRequest::login(data_get($node, 'author.login', 'ghost')),
            'state' => strtolower((string) $node['state']),
            'is_draft' => (bool) $node['isDraft'],
            'head_ref' => $node['headRefName'],
            'head_sha' => $node['headRefOid'],
            'base_ref' => $node['baseRefName'],
            'additions' => (int) $node['additions'],
            'deletions' => (int) $node['deletions'],
            'changed_files' => (int) $node['changedFiles'],
            'commits' => $commits,
            'checks' => match (data_get($node, 'commits.nodes.0.commit.statusCheckRollup.state')) {
                'SUCCESS' => 'passing',
                'FAILURE', 'ERROR' => 'failing',
                'PENDING', 'EXPECTED' => 'pending',
                default => null,
            },
            'requested_reviewers' => array_values(array_filter(array_map(function (array $request): ?string {
                $reviewer = $request['requestedReviewer'] ?? [];

                return isset($reviewer['slug']) ? 'team:' . $reviewer['slug'] : (isset($reviewer['login']) ? PullRequest::login($reviewer['login']) : null);
            }, data_get($node, 'reviewRequests.nodes', [])))),
            'assignees' => array_map(fn (array $assignee): string => PullRequest::login($assignee['login']), data_get($node, 'assignees.nodes', [])),
            'reviews' => $this->reviews($pullRequest, data_get($node, 'reviews.nodes', []), (string) $node['headRefOid'], $commits),
            'linear_issues' => $this->linearIssues((string) $node['title'], (string) $node['headRefName'], (string) ($node['body'] ?? '')),
            'opened_at' => $node['createdAt'],
            'github_updated_at' => $node['updatedAt'],
        ]);

        $changed = ! $pullRequest->exists || $pullRequest->isDirty();
        $pullRequest->save();
        $this->readUnsentComments($pullRequest);

        return $changed;
    }

    /**
     * Each person's latest word. A comment never replaces an approval or a change request, and a dismissed approval is
     * remembered as one, so new commits alone do not bring the pull request back.
     *
     * @param  list<array<string, mixed>>  $nodes  oldest first
     * @return array<string, array{state: string, commitSha: string|null, commits: int|null, dismissed: bool, name: string, commented?: array{commitSha: string|null, commits: int|null}}>
     */
    private function reviews(PullRequest $pullRequest, array $nodes, string $headSha, int $commits): array
    {
        $reviews = [];

        foreach ($nodes as $node) {
            $login = PullRequest::login(data_get($node, 'author.login'));
            $state = strtolower((string) $node['state']);

            if ($login === '' || $state === 'pending') {
                continue;
            }

            $before = $reviews[$login] ?? null;
            $stored = $pullRequest->reviewOf($login);
            $sha = data_get($node, 'commit.oid');
            $isDismissed = $state === 'dismissed';

            if ($isDismissed) {
                $state = $stored !== null && $stored['state'] === 'approved' && $stored['commitSha'] === $sha ? 'approved' : 'dismissed';
            } elseif ($state === 'commented' && ($before['state'] ?? null) === 'approved') {
                // The approval stays as it was: a later dismissal is matched to it by its commit. What the person
                // saw since then counts for "new commits".
                $seen = $sha === $before['commitSha'] ? $before : ($stored['commented'] ?? null);
                $reviews[$login] = self::review('approved', $before['commitSha'], $before['commits'], $before['dismissed'], $before['name'], ['commitSha' => $sha, 'commits' => $sha === $headSha ? $commits : ($seen !== null && $seen['commitSha'] === $sha ? $seen['commits'] : null)]);

                continue;
            } elseif ($state === 'commented' && ($before['state'] ?? null) === 'changes_requested') {
                $state = $before['state'];
            }

            $reviews[$login] = self::review(
                $state,
                $sha,
                // How many commits there were then, known only when Yak saw the review while its commit was the head.
                $sha === $headSha ? $commits : ($stored !== null && $stored['commitSha'] === $sha ? $stored['commits'] : null),
                $isDismissed,
                (string) (data_get($node, 'author.name') ?: data_get($node, 'author.login')),
            );
        }

        return $reviews;
    }

    /**
     * @param  array{commitSha: string|null, commits: int|null}|null  $commented  a comment on a later commit than an approval
     * @return array{state: string, commitSha: string|null, commits: int|null, dismissed: bool, name: string, commented?: array{commitSha: string|null, commits: int|null}}
     */
    private static function review(string $state, ?string $commitSha, ?int $commits, bool $isDismissed, string $name, ?array $commented = null): array
    {
        $review = ['state' => $state, 'commitSha' => $commitSha, 'commits' => $commits, 'dismissed' => $isDismissed, 'name' => $name];

        return $commented === null ? $review : [...$review, 'commented' => $commented];
    }

    /**
     * @return list<string>
     */
    private function linearIssues(string $title, string $branch, string $body): array
    {
        preg_match_all('/\b([A-Z]{2,6}-\d+)\b/', $title, $inTitle);
        preg_match_all('~(?:^|/)([a-z]{2,6}-\d+)(?=-|$)~i', $branch, $inBranch);
        preg_match_all('~(?:linear\.app/[\w-]+/issue/|\b(?i:fixes|closes|resolves|part of)\s+)([A-Z]{2,6}-\d+)\b~', $body, $inBody);

        return array_values(array_unique(array_map(strtoupper(...), [...$inTitle[1], ...$inBranch[1], ...$inBody[1]])));
    }

    /** Somebody with comments that they did not send yet can have sent them on GitHub. */
    private function readUnsentComments(PullRequest $pullRequest): void
    {
        $logins = array_keys($pullRequest->unsent_comments ?? []);

        if ($logins !== []) {
            User::query()->whereNotNull('github_login')->get()
                ->filter(fn (User $person): bool => in_array(PullRequest::login($person->github_login), $logins, true))
                ->each(fn (User $person) => UnsentComments::read($person, hasNews: true, pullRequestId: $pullRequest->id));
        }
    }

    /** Open pages of everyone who can open the repository load their list and their number again. */
    private function tellPeople(Repository $repository): void
    {
        $people = User::query();
        app(RepositoryPeople::class)->scopePeople($people, $repository);

        foreach ($people->pluck('id') as $id) {
            // A socket server that is down must not fail the sync: the page catches up on its next load.
            rescue(fn () => PullRequestsChanged::dispatch((int) $id, ['reviewList', 'reviewCount']));
        }
    }
}
