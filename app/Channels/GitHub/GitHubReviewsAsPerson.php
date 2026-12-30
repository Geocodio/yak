<?php

namespace App\Channels\GitHub;

use App\Exceptions\GitHubNeedsToken;
use App\Exceptions\GitHubRequestFailed;
use App\Models\User;

/**
 * A pull request as its reviewer sees it on GitHub, and the review they write there: the pending review with its
 * comments, the files they viewed, and the outcome they send. Only queued jobs use it. Every method throws
 * {@see GitHubNeedsToken} without a usable token and {@see GitHubRequestFailed} when GitHub refuses or does not answer.
 *
 * @phpstan-type Person array{login: string, name: string, avatarUrl: ?string, isBot: bool}
 * @phpstan-type Commit array{sha: string, title: string, at: string, author: string, parentSha: ?string}
 * @phpstan-type ReviewThread array{id: string, path: string, side: 'new'|'old', line: ?int, startLine: ?int, originalLine: ?int, isResolved: bool, isOutdated: bool, comments: list<array{id: string, author: Person, body: string, createdAt: string, url: string, isPending: bool, isMine: bool}>}
 * @phpstan-type ReviewedPullRequest array{
 *     nodeId: string,
 *     number: int,
 *     title: string,
 *     url: string,
 *     state: 'open'|'merged'|'closed',
 *     isDraft: bool,
 *     author: Person,
 *     isAuthor: bool,
 *     createdAt: string,
 *     body: string,
 *     baseBranch: string,
 *     headBranch: string,
 *     headSha: string,
 *     additions: int,
 *     deletions: int,
 *     fileCount: int,
 *     checks: list<array{name: string, state: 'passing'|'failing'|'running'|'skipped', url: ?string}>,
 *     reviewers: list<array{person: Person, state: 'waiting'|'approved'|'changes_requested'|'commented'|'dismissed'}>,
 *     needsApproval: bool,
 *     commits: list<Commit>,
 *     lastReview: array{sha: ?string, state: string, at: string, url: string}|null,
 *     threads: list<ReviewThread>,
 *     viewed: array<string, 'viewed'|'changed'|null>,
 * }
 */
class GitHubReviewsAsPerson
{
    private const PERSON = '__typename login avatarUrl ... on User { name }';

    private const FILES = 'files(first: 100, after: $files) { pageInfo { hasNextPage endCursor } nodes { path viewerViewedState } }';

    private const THREADS = 'reviewThreads(first: 100, after: $threads) { pageInfo { hasNextPage endCursor } nodes { id path diffSide line startLine originalLine originalStartLine isResolved isOutdated comments(first: 50) { nodes { id body createdAt url state viewerDidAuthor author { ' . self::PERSON . ' } } } } }';

    private const PENDING_PER_REQUEST = 50;

    /** GitHub runs the mutations of one request one after the other; more than this is slow. */
    public const int VIEWED_PER_REQUEST = 40;

    public function __construct(private readonly GitHubAsPerson $github) {}

    /**
     * Null when GitHub has no such pull request.
     *
     * @return ReviewedPullRequest|null
     *
     * @throws GitHubNeedsToken
     * @throws GitHubRequestFailed
     */
    public function pullRequest(User $user, string $repoFullName, int $number): ?array
    {
        $person = self::PERSON;
        $login = (string) $user->github_login;
        $variables = $this->variables($repoFullName, $number);

        try {
            $found = $this->github->ask($user, 'query($owner: String!, $name: String!, $number: Int!, $login: String!, $files: String, $threads: String) { repository(owner: $owner, name: $name) { pullRequest(number: $number) {
                id number title url state isDraft createdAt body baseRefName headRefName headRefOid additions deletions changedFiles viewerDidAuthor reviewDecision
                author { ' . $person . ' }
                latestReviews(first: 50) { nodes { state author { ' . $person . ' } } }
                reviewRequests(first: 50) { nodes { requestedReviewer { __typename ... on User { login name avatarUrl } ... on Bot { login avatarUrl } ... on Team { name } } } }
                mine: reviews(last: 1, author: $login, states: [APPROVED, CHANGES_REQUESTED, COMMENTED, DISMISSED]) { nodes { state submittedAt url commit { oid } } }
                commits(last: 100) { nodes { commit { oid messageHeadline committedDate author { name user { login name } } parents(first: 1) { nodes { oid } } } } }
                head: commits(last: 1) { nodes { commit { statusCheckRollup { contexts(first: 100) { nodes { __typename ... on CheckRun { name status conclusion detailsUrl checkSuite { app { slug } workflowRun { event workflow { name } } } } ... on StatusContext { context state targetUrl } } } } } } }
                ' . self::FILES . ' ' . self::THREADS . '
            } } }', [...$variables, 'login' => $login, 'files' => null, 'threads' => null], 'repository.pullRequest');
        } catch (GitHubRequestFailed $failure) {
            return $failure->type === 'NOT_FOUND' ? null : throw $failure;
        }

        if (! is_array($found)) {
            return null;
        }

        $files = [...$found['files']['nodes'] ?? [], ...$this->otherPages($user, $variables, 'files', self::FILES, $found['files']['pageInfo'] ?? [])];
        $threads = [...$found['reviewThreads']['nodes'] ?? [], ...$this->otherPages($user, $variables, 'threads', self::THREADS, $found['reviewThreads']['pageInfo'] ?? [])];
        $viewed = [];

        foreach ($files as $file) {
            // Every file is in it, so it also says which files the pull request has.
            $viewed[(string) $file['path']] = ['VIEWED' => 'viewed', 'DISMISSED' => 'changed'][$file['viewerViewedState'] ?? ''] ?? null;
        }

        $mine = $found['mine']['nodes'][0] ?? null;

        return [
            'nodeId' => (string) $found['id'],
            'number' => (int) $found['number'],
            'title' => (string) $found['title'],
            'url' => (string) $found['url'],
            'state' => match ($found['state']) {
                'MERGED' => 'merged',
                'CLOSED' => 'closed',
                default => 'open',
            },
            'isDraft' => (bool) $found['isDraft'],
            'author' => self::person($found['author']),
            'isAuthor' => (bool) $found['viewerDidAuthor'],
            'createdAt' => (string) $found['createdAt'],
            'body' => (string) $found['body'],
            'baseBranch' => (string) $found['baseRefName'],
            'headBranch' => (string) $found['headRefName'],
            'headSha' => (string) $found['headRefOid'],
            'additions' => (int) $found['additions'],
            'deletions' => (int) $found['deletions'],
            'fileCount' => (int) $found['changedFiles'],
            'checks' => self::checks($found['head']['nodes'][0]['commit']['statusCheckRollup']['contexts']['nodes'] ?? []),
            'reviewers' => self::reviewers($found),
            'needsApproval' => ($found['reviewDecision'] ?? null) === 'REVIEW_REQUIRED',
            'commits' => array_values(array_map(fn (array $node): array => [
                'sha' => (string) $node['commit']['oid'],
                'title' => (string) $node['commit']['messageHeadline'],
                'at' => (string) $node['commit']['committedDate'],
                'author' => (string) ($node['commit']['author']['user']['name'] ?? $node['commit']['author']['user']['login'] ?? $node['commit']['author']['name'] ?? ''),
                'parentSha' => $node['commit']['parents']['nodes'][0]['oid'] ?? null,
            ], $found['commits']['nodes'] ?? [])),
            'lastReview' => $mine === null ? null : ['sha' => $mine['commit']['oid'] ?? null, 'state' => strtolower((string) $mine['state']), 'at' => (string) $mine['submittedAt'], 'url' => (string) $mine['url']],
            'threads' => array_values(array_map(self::thread(...), $threads)),
            'viewed' => $viewed,
        ];
    }

    /**
     * The person's own pending review with its comments; null when they have none. GitHub shows nobody the pending review of
     * somebody else.
     *
     * @return array{pullRequestId: string, headSha: string, reviewId: ?string, reviewBody: string, comments: list<array{id: string, path: string, side: 'new'|'old', line: ?int, startLine: ?int, body: string}>}|null null when GitHub has no such pull request
     *
     * @throws GitHubNeedsToken
     * @throws GitHubRequestFailed
     */
    public function pendingReview(User $user, string $repoFullName, int $number): ?array
    {
        $variables = $this->variables($repoFullName, $number);
        // Only the thread of a comment says on which side of the diff it is.
        $found = $this->github->ask($user, 'query($owner: String!, $name: String!, $number: Int!, $threads: String) { repository(owner: $owner, name: $name) { pullRequest(number: $number) { id headRefOid reviews(first: 1, states: [PENDING]) { nodes { id body } } ' . self::THREADS . ' } } }', [...$variables, 'threads' => null], 'repository.pullRequest');

        if (! is_array($found)) {
            return null;
        }

        $threads = array_map(self::thread(...), [...$found['reviewThreads']['nodes'] ?? [], ...$this->otherPages($user, $variables, 'threads', self::THREADS, $found['reviewThreads']['pageInfo'] ?? [])]);
        $pending = array_filter($threads, fn (array $thread): bool => $thread['comments'][0]['isPending'] ?? false);

        return [
            'pullRequestId' => (string) $found['id'],
            'headSha' => (string) $found['headRefOid'],
            'reviewId' => $found['reviews']['nodes'][0]['id'] ?? null,
            'reviewBody' => (string) ($found['reviews']['nodes'][0]['body'] ?? ''),
            'comments' => array_values(array_map(fn (array $thread): array => ['id' => $thread['comments'][0]['id'], 'path' => $thread['path'], 'side' => $thread['side'], 'line' => $thread['line'] ?? $thread['originalLine'], 'startLine' => $thread['startLine'], 'body' => $thread['comments'][0]['body']], $pending)),
        ];
    }

    /**
     * The person's own pending comments on many pull requests at once. A pull request that GitHub does not show is left out.
     *
     * @param  array<string, list<int>>  $numbersByRepository  by the full name on GitHub
     * @return array<string, array<int, list<string>>> the ids of the comments
     *
     * @throws GitHubNeedsToken
     * @throws GitHubRequestFailed
     */
    public function pendingComments(User $user, array $numbersByRepository): array
    {
        $pending = [];
        $wanted = [];

        foreach ($numbersByRepository as $repoFullName => $numbers) {
            foreach ($numbers as $number) {
                $wanted[] = [$repoFullName, $number];
            }
        }

        foreach (array_chunk($wanted, self::PENDING_PER_REQUEST) as $chunk) {
            $numbers = [];

            foreach ($chunk as [$repoFullName, $number]) {
                $numbers[$repoFullName][] = $number;
            }

            $declarations = $selection = [];
            $variables = [];

            foreach (array_keys($numbers) as $index => $repoFullName) {
                [$variables["owner{$index}"], $variables["name{$index}"]] = explode('/', $repoFullName, 2) + [1 => ''];
                $declarations[] = "\$owner{$index}: String!, \$name{$index}: String!";
                $pulls = array_map(fn (int $number): string => "pull{$number}: pullRequest(number: {$number}) { reviews(first: 1, states: [PENDING]) { nodes { comments(first: 100) { nodes { id } } } } }", $numbers[$repoFullName]);
                $selection[] = "repository{$index}: repository(owner: \$owner{$index}, name: \$name{$index}) { " . implode(' ', $pulls) . ' }';
            }

            // `*` gives every repository, in the order of the question. One that the person cannot open is null.
            $found = (array) $this->github->ask($user, 'query(' . implode(', ', $declarations) . ') { ' . implode(' ', $selection) . ' }', $variables, '*');

            foreach (array_keys($numbers) as $index => $repoFullName) {
                foreach ($numbers[$repoFullName] as $number) {
                    $pull = $found[$index]["pull{$number}"] ?? null;

                    if ($pull !== null) {
                        $pending[$repoFullName][$number] = array_column($pull['reviews']['nodes'][0]['comments']['nodes'] ?? [], 'id');
                    }
                }
            }
        }

        return $pending;
    }

    /**
     * Starts the person's pending review and returns its id.
     *
     * @param  string  $commitSha  the commit the person had on screen: GitHub takes the newest one otherwise
     *
     * @throws GitHubNeedsToken
     * @throws GitHubRequestFailed
     */
    public function startReview(User $user, string $pullRequestId, string $commitSha): string
    {
        return (string) $this->github->ask($user, 'mutation($input: AddPullRequestReviewInput!) { addPullRequestReview(input: $input) { pullRequestReview { id } } }', ['input' => ['pullRequestId' => $pullRequestId, 'commitOID' => $commitSha]], 'addPullRequestReview.pullRequestReview.id');
    }

    /**
     * Adds a comment on one or several lines to a pending review and returns its id; null when the diff on GitHub has no such line.
     *
     * @param  'new'|'old'  $side
     *
     * @throws GitHubNeedsToken
     * @throws GitHubRequestFailed
     */
    public function addComment(User $user, string $reviewId, string $path, string $side, int $line, ?int $startLine, string $body): ?string
    {
        $input = ['pullRequestReviewId' => $reviewId, 'path' => $path, 'line' => $line, 'side' => $side === 'old' ? 'LEFT' : 'RIGHT', 'body' => $body];

        if ($startLine !== null && $startLine < $line) {
            $input += ['startLine' => $startLine, 'startSide' => $input['side']];
        }

        try {
            return $this->github->ask($user, 'mutation($input: AddPullRequestReviewThreadInput!) { addPullRequestReviewThread(input: $input) { thread { comments(first: 1) { nodes { id } } } } }', ['input' => $input], 'addPullRequestReviewThread.thread.comments.nodes.0.id');
        } catch (GitHubRequestFailed $failure) {
            return $failure->type === 'UNPROCESSABLE' ? null : throw $failure;
        }
    }

    /**
     * False when the comment is gone.
     *
     * @throws GitHubNeedsToken
     * @throws GitHubRequestFailed
     */
    public function updateComment(User $user, string $commentId, string $body): bool
    {
        return $this->unlessGone(fn () => $this->github->ask($user, 'mutation($id: ID!, $body: String!) { updatePullRequestReviewComment(input: {pullRequestReviewCommentId: $id, body: $body}) { pullRequestReviewComment { id } } }', ['id' => $commentId, 'body' => $body], 'updatePullRequestReviewComment.pullRequestReviewComment.id'));
    }

    /**
     * False when the comment is gone already.
     *
     * @throws GitHubNeedsToken
     * @throws GitHubRequestFailed
     */
    public function deleteComment(User $user, string $commentId): bool
    {
        return $this->unlessGone(fn () => $this->github->ask($user, 'mutation($id: ID!) { deletePullRequestReviewComment(input: {id: $id}) { clientMutationId } }', ['id' => $commentId], 'deletePullRequestReviewComment'));
    }

    /**
     * Marks files as viewed, or as not viewed, for this person.
     *
     * @param  array<string, bool>  $viewedByPath
     * @return list<string> the files whose mark GitHub refused, while it took others of the same request
     *
     * @throws GitHubNeedsToken
     * @throws GitHubRequestFailed
     */
    public function setViewed(User $user, string $pullRequestId, array $viewedByPath): array
    {
        $refused = [];

        foreach (array_chunk($viewedByPath, self::VIEWED_PER_REQUEST, preserve_keys: true) as $chunk) {
            $variables = ['id' => $pullRequestId];
            $declarations = '$id: ID!';
            $mutations = '';

            foreach (array_keys($chunk) as $index => $path) {
                $variables["path{$index}"] = (string) $path;
                $declarations .= ", \$path{$index}: String!";
                $mutations .= " file{$index}: " . ($chunk[$path] ? 'markFileAsViewed' : 'unmarkFileAsViewed') . "(input: {pullRequestId: \$id, path: \$path{$index}}) { clientMutationId }";
            }

            // GitHub goes on after a mark it refuses, and answers null for that one.
            $answers = $this->github->ask($user, "mutation({$declarations}) {{$mutations} }", $variables, '*');
            $refused = [...$refused, ...array_keys(array_filter(array_combine(array_keys($chunk), $answers), is_null(...)))];
        }

        return array_map(strval(...), $refused);
    }

    /**
     * Sends the pending review, or a review of its own when the person has none.
     *
     * @param  'COMMENT'|'APPROVE'|'REQUEST_CHANGES'  $event
     * @param  string  $commitSha  the commit the person had on screen, for a review that starts now
     * @return string the URL of the review
     *
     * @throws GitHubNeedsToken
     * @throws GitHubRequestFailed
     */
    public function submit(User $user, string $pullRequestId, ?string $reviewId, string $commitSha, string $event, string $body): string
    {
        return $reviewId === null
            ? (string) $this->github->ask($user, 'mutation($input: AddPullRequestReviewInput!) { addPullRequestReview(input: $input) { pullRequestReview { url } } }', ['input' => ['pullRequestId' => $pullRequestId, 'commitOID' => $commitSha, 'event' => $event, 'body' => $body]], 'addPullRequestReview.pullRequestReview.url')
            : (string) $this->github->ask($user, 'mutation($input: SubmitPullRequestReviewInput!) { submitPullRequestReview(input: $input) { pullRequestReview { url } } }', ['input' => ['pullRequestReviewId' => $reviewId, 'event' => $event, 'body' => $body]], 'submitPullRequestReview.pullRequestReview.url');
    }

    /**
     * @param  callable(): mixed  $mutation
     */
    private function unlessGone(callable $mutation): bool
    {
        try {
            $mutation();

            return true;
        } catch (GitHubRequestFailed $failure) {
            return $failure->type === 'NOT_FOUND' ? false : throw $failure;
        }
    }

    /**
     * @return array{owner: string, name: string, number: int}
     */
    private function variables(string $repoFullName, int $number): array
    {
        [$owner, $name] = explode('/', $repoFullName, 2) + [1 => ''];

        return ['owner' => $owner, 'name' => $name, 'number' => $number];
    }

    /**
     * The nodes after the first page of a connection.
     *
     * @param  array<string, mixed>  $variables
     * @param  'files'|'threads'  $cursor
     * @param  array{hasNextPage?: bool, endCursor?: ?string}  $page
     * @return list<array<string, mixed>>
     */
    private function otherPages(User $user, array $variables, string $cursor, string $selection, array $page): array
    {
        $connection = $cursor === 'threads' ? 'reviewThreads' : 'files';
        $nodes = [];

        while ($page['hasNextPage'] ?? false) {
            $found = (array) $this->github->ask($user, "query(\$owner: String!, \$name: String!, \$number: Int!, \${$cursor}: String) { repository(owner: \$owner, name: \$name) { pullRequest(number: \$number) { {$selection} } } }", [...$variables, $cursor => $page['endCursor'] ?? null], "repository.pullRequest.{$connection}");
            $nodes = [...$nodes, ...array_values($found['nodes'] ?? [])];
            $page = $found['pageInfo'] ?? [];
        }

        return $nodes;
    }

    /**
     * @param  array<string, mixed>|null  $actor  null for a deleted account
     * @return Person
     */
    private static function person(?array $actor): array
    {
        $login = (string) ($actor['login'] ?? 'ghost');

        return ['login' => $login, 'name' => (string) ($actor['name'] ?? $login), 'avatarUrl' => $actor['avatarUrl'] ?? null, 'isBot' => ($actor['__typename'] ?? null) === 'Bot'];
    }

    /**
     * A check that ran again is in the list twice: the last one counts. Two workflows or apps can each have a check with
     * the same name, and so can one workflow that runs for two events: those all count.
     *
     * @param  list<array<string, mixed>>  $contexts
     * @return list<array{name: string, state: 'passing'|'failing'|'running'|'skipped', url: ?string}>
     */
    private static function checks(array $contexts): array
    {
        $checks = [];

        foreach ($contexts as $context) {
            $suite = $context['checkSuite'] ?? null;
            $check = self::check($context);
            $checks[json_encode([$suite['app']['slug'] ?? null, $suite['workflowRun']['workflow']['name'] ?? null, $suite['workflowRun']['event'] ?? null, $check['name']])] = $check;
        }

        return array_values($checks);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{name: string, state: 'passing'|'failing'|'running'|'skipped', url: ?string}
     */
    private static function check(array $context): array
    {
        $isCheckRun = ($context['__typename'] ?? '') === 'CheckRun';
        $result = $isCheckRun && ($context['status'] ?? '') !== 'COMPLETED' ? 'PENDING' : (string) ($context[$isCheckRun ? 'conclusion' : 'state'] ?? 'PENDING');

        return [
            'name' => (string) ($context[$isCheckRun ? 'name' : 'context'] ?? ''),
            'state' => match ($result) {
                'SUCCESS' => 'passing',
                'PENDING', 'EXPECTED' => 'running',
                'NEUTRAL', 'SKIPPED', 'STALE' => 'skipped',
                default => 'failing',
            },
            'url' => $context[$isCheckRun ? 'detailsUrl' : 'targetUrl'] ?? null,
        ];
    }

    /**
     * Everybody who reviewed, and everybody who is asked to: a new request to somebody who reviewed waits again.
     *
     * @param  array<string, mixed>  $found
     * @return list<array{person: Person, state: 'waiting'|'approved'|'changes_requested'|'commented'|'dismissed'}>
     */
    private static function reviewers(array $found): array
    {
        $reviewers = [];

        foreach ($found['latestReviews']['nodes'] ?? [] as $review) {
            $person = self::person($review['author']);
            $state = strtolower((string) $review['state']);

            if (in_array($state, ['approved', 'changes_requested', 'commented', 'dismissed'], true) && $person['login'] !== ($found['author']['login'] ?? null)) {
                $reviewers[$person['login']] = ['person' => $person, 'state' => $state];
            }
        }

        foreach ($found['reviewRequests']['nodes'] ?? [] as $request) {
            $requested = $request['requestedReviewer'] ?? null;

            if (is_array($requested)) {
                $person = self::person(['login' => $requested['login'] ?? $requested['name'] ?? '', ...$requested]);
                $reviewers[$person['login']] = ['person' => $person, 'state' => 'waiting'];
            }
        }

        return array_values($reviewers);
    }

    /**
     * @param  array<string, mixed>  $thread
     * @return ReviewThread
     */
    private static function thread(array $thread): array
    {
        return [
            'id' => (string) $thread['id'],
            'path' => (string) $thread['path'],
            'side' => ($thread['diffSide'] ?? null) === 'LEFT' ? 'old' : 'new',
            'line' => $thread['line'] ?? null,
            // GitHub names the one line of a comment as its first line too.
            'startLine' => ($thread['startLine'] ?? null) === ($thread['line'] ?? null) ? null : $thread['startLine'],
            'originalLine' => $thread['originalLine'] ?? null,
            'isResolved' => (bool) $thread['isResolved'],
            'isOutdated' => (bool) $thread['isOutdated'],
            'comments' => array_values(array_map(fn (array $comment): array => [
                'id' => (string) $comment['id'],
                'author' => self::person($comment['author']),
                'body' => (string) $comment['body'],
                'createdAt' => (string) $comment['createdAt'],
                'url' => (string) $comment['url'],
                'isPending' => $comment['state'] === 'PENDING',
                'isMine' => (bool) $comment['viewerDidAuthor'],
            ], $thread['comments']['nodes'] ?? [])),
        ];
    }
}
