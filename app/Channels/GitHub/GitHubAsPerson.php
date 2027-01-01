<?php

namespace App\Channels\GitHub;

use App\Enums\RepositoryPermission;
use App\Exceptions\GitHubNeedsToken;
use App\Exceptions\GitHubRequestFailed;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * GitHub calls made with a person's own user token, so GitHub accepts or refuses them under that person's rights.
 * Only queued jobs use it. A missing token, or one GitHub answers 401 to, throws {@see GitHubNeedsToken}; the
 * refused token is forgotten so the person is asked to connect again.
 *
 * @phpstan-type PullRequestState array{
 *     nodeId: string,
 *     state: string,
 *     isDraft: bool,
 *     headSha: string,
 *     mergeStateStatus: string,
 *     reviewDecision: string|null,
 *     canBypass: bool,
 *     viewerPermission: string|null,
 *     requiredApprovals: int|null,
 *     approvals: list<string>,
 *     changesRequestedBy: list<string>,
 *     checks: list<array{name: string, isFailing: bool, isRunning: bool, isRequired: bool, url: string|null}>,
 *     activity: list<Activity>,
 * }
 * @phpstan-type Activity array{kind: 'comment'|'review', author: string, at: string, url: string|null, excerpt: string, reviewState: string|null}
 * @phpstan-type Outcome array{ok: bool, status: int, message: string|null}
 */
class GitHubAsPerson
{
    private const TIMEOUT_SECONDS = 20;

    private const PULL_REQUEST_QUERY = <<<'GRAPHQL'
query($owner: String!, $name: String!, $number: Int!) {
  repository(owner: $owner, name: $name) {
    viewerPermission
    pullRequest(number: $number) {
      id
      state
      isDraft
      headRefOid
      mergeStateStatus
      reviewDecision
      viewerCanMergeAsAdmin
      baseRef { branchProtectionRule { requiredApprovingReviewCount } }
      latestOpinionatedReviews(first: 50) { nodes { state author { login } } }
      comments(last: 10) { nodes { createdAt url bodyText author { __typename login } } }
      reviews(last: 10) { nodes { submittedAt state url bodyText author { __typename login } } }
      commits(last: 1) {
        nodes {
          commit {
            statusCheckRollup {
              contexts(first: 100) {
                nodes {
                  __typename
                  ... on CheckRun { name status conclusion detailsUrl isRequired(pullRequestNumber: $number) }
                  ... on StatusContext { context state targetUrl isRequired(pullRequestNumber: $number) }
                }
              }
            }
          }
        }
      }
    }
  }
}
GRAPHQL;

    public function __construct(private readonly GitHubUserTokens $tokens) {}

    /**
     * The accounts that installed the app and that this person can see, by installation.
     *
     * @return array<int, array{accountId: int, login: string, isPersonal: bool}>
     *
     * @throws GitHubNeedsToken
     * @throws GitHubRequestFailed
     */
    public function installations(User $user): array
    {
        $installations = [];
        $page = 0;

        do {
            $page++;
            $response = $this->send($user, fn (PendingRequest $client): Response => $client->get('https://api.github.com/user/installations', ['per_page' => 100, 'page' => $page]));

            if (! $response->successful()) {
                throw new GitHubRequestFailed('GitHub did not answer (HTTP ' . $response->status() . ').');
            }

            $answer = (array) $response->json('installations', []);

            foreach ($answer as $installation) {
                if (($installation['suspended_at'] ?? null) === null) {
                    $installations[(int) $installation['id']] = [
                        'accountId' => (int) ($installation['account']['id'] ?? 0),
                        'login' => (string) ($installation['account']['login'] ?? ''),
                        'isPersonal' => ($installation['account']['type'] ?? null) === 'User',
                    ];
                }
            }
        } while (count($answer) === 100);

        return $installations;
    }

    /**
     * The repositories of one installation of the app that this person can open, with what they may do in each.
     *
     * @return list<array{id: int, full_name: string, name: string, description: ?string, default_branch: string, clone_url: string, pushed_at: ?string, private: bool, language: ?string, archived: bool, permission: string}>
     *
     * @throws GitHubNeedsToken
     * @throws GitHubRequestFailed
     */
    public function installationRepositories(User $user, int $installationId): array
    {
        $repositories = [];
        $page = 0;

        do {
            $page++;
            $response = $this->send($user, fn (PendingRequest $client): Response => $client->get("https://api.github.com/user/installations/{$installationId}/repositories", ['per_page' => 100, 'page' => $page]));

            // GitHub hides an installation that the person cannot see at all behind a 403 or 404.
            if (in_array($response->status(), [403, 404], true) && $repositories === [] && $response->header('x-ratelimit-remaining') !== '0') {
                return [];
            }

            if (! $response->successful()) {
                throw new GitHubRequestFailed('GitHub did not answer (HTTP ' . $response->status() . ').');
            }

            $answer = (array) $response->json('repositories', []);

            foreach ($answer as $repository) {
                $permission = RepositoryPermission::fromGitHub((array) ($repository['permissions'] ?? []));

                if ($permission !== null) {
                    $repositories[] = [
                        'id' => (int) $repository['id'],
                        'full_name' => (string) $repository['full_name'],
                        'name' => (string) $repository['name'],
                        'description' => $repository['description'] ?? null,
                        'default_branch' => (string) ($repository['default_branch'] ?? 'main'),
                        'clone_url' => (string) ($repository['clone_url'] ?? "https://github.com/{$repository['full_name']}.git"),
                        'pushed_at' => $repository['pushed_at'] ?? null,
                        'private' => (bool) ($repository['private'] ?? true),
                        'language' => $repository['language'] ?? null,
                        'archived' => (bool) ($repository['archived'] ?? false),
                        'permission' => $permission->value,
                    ];
                }
            }
        } while (count($answer) === 100);

        usort($repositories, fn (array $a, array $b): int => strcmp((string) $b['pushed_at'], (string) $a['pushed_at']));

        return $repositories;
    }

    /**
     * The pull request as GitHub shows it to this person, or null when it does not exist.
     *
     * @return PullRequestState|null
     *
     * @throws GitHubNeedsToken
     * @throws GitHubRequestFailed
     */
    public function pullRequest(User $user, string $repoFullName, int $number): ?array
    {
        [$owner, $name] = explode('/', $repoFullName, 2) + [1 => ''];
        $response = $this->graphql($user, self::PULL_REQUEST_QUERY, ['owner' => $owner, 'name' => $name, 'number' => $number]);
        $json = $response->json();
        $repository = $json['data']['repository'] ?? null;
        $pullRequest = $repository['pullRequest'] ?? null;

        if (! is_array($pullRequest)) {
            $error = $json['errors'][0] ?? null;

            if ($response->successful() && ($error === null || ($error['type'] ?? null) === 'NOT_FOUND')) {
                return null;
            }

            throw new GitHubRequestFailed(is_string($error['message'] ?? null) ? $error['message'] : (is_string($json['message'] ?? null) ? $json['message'] : 'GitHub did not answer (HTTP ' . $response->status() . ').'), isForbidden: ($error['type'] ?? null) === 'FORBIDDEN');
        }

        $reviews = $pullRequest['latestOpinionatedReviews']['nodes'] ?? [];
        $checks = [];

        foreach ($pullRequest['commits']['nodes'][0]['commit']['statusCheckRollup']['contexts']['nodes'] ?? [] as $context) {
            $isCheckRun = ($context['__typename'] ?? '') === 'CheckRun';
            $conclusion = $isCheckRun ? ($context['conclusion'] ?? null) : ($context['state'] ?? null);
            $isRunning = $isCheckRun ? ($context['status'] ?? '') !== 'COMPLETED' : in_array($context['state'] ?? '', ['PENDING', 'EXPECTED'], true);

            $checks[] = [
                'name' => (string) ($isCheckRun ? ($context['name'] ?? '') : ($context['context'] ?? '')),
                'isFailing' => ! $isRunning && in_array($conclusion, ['FAILURE', 'TIMED_OUT', 'CANCELLED', 'STARTUP_FAILURE', 'ACTION_REQUIRED', 'ERROR'], true),
                'isRunning' => $isRunning,
                'isRequired' => (bool) ($context['isRequired'] ?? false),
                'url' => $context[$isCheckRun ? 'detailsUrl' : 'targetUrl'] ?? null,
            ];
        }

        return [
            'nodeId' => (string) $pullRequest['id'],
            'state' => (string) $pullRequest['state'],
            'isDraft' => (bool) $pullRequest['isDraft'],
            'headSha' => (string) $pullRequest['headRefOid'],
            'mergeStateStatus' => (string) $pullRequest['mergeStateStatus'],
            'reviewDecision' => $pullRequest['reviewDecision'] ?? null,
            'canBypass' => (bool) ($pullRequest['viewerCanMergeAsAdmin'] ?? false),
            'viewerPermission' => $repository['viewerPermission'] ?? null,
            'requiredApprovals' => $pullRequest['baseRef']['branchProtectionRule']['requiredApprovingReviewCount'] ?? null,
            'approvals' => $this->loginsWithState($reviews, 'APPROVED'),
            'changesRequestedBy' => $this->loginsWithState($reviews, 'CHANGES_REQUESTED'),
            'checks' => $checks,
            'activity' => $this->activity($pullRequest),
        ];
    }

    /**
     * The latest conversation comments and submitted reviews (a review comment or a reply arrives as a review), oldest
     * first. A pending review has no submit time and is left out.
     *
     * @param  array<string, mixed>  $pullRequest
     * @return list<Activity>
     */
    private function activity(array $pullRequest): array
    {
        $activity = [];

        foreach ((array) data_get($pullRequest, 'comments.nodes', []) as $comment) {
            if (is_string($comment['createdAt'] ?? null)) {
                $activity[] = ['kind' => 'comment', 'author' => self::authorLogin($comment), 'at' => $comment['createdAt'], 'url' => $comment['url'] ?? null, 'excerpt' => self::excerpt((string) ($comment['bodyText'] ?? '')), 'reviewState' => null];
            }
        }

        foreach ((array) data_get($pullRequest, 'reviews.nodes', []) as $review) {
            if (is_string($review['submittedAt'] ?? null)) {
                $activity[] = ['kind' => 'review', 'author' => self::authorLogin($review), 'at' => $review['submittedAt'], 'url' => $review['url'] ?? null, 'excerpt' => self::excerpt((string) ($review['bodyText'] ?? '')), 'reviewState' => is_string($review['state'] ?? null) ? $review['state'] : null];
            }
        }

        usort($activity, fn (array $a, array $b): int => strcmp($a['at'], $b['at']));

        return $activity;
    }

    /**
     * The login as the REST API and the webhooks name it: GraphQL leaves out the `[bot]` of an app.
     *
     * @param  array<string, mixed>  $item
     */
    private static function authorLogin(array $item): string
    {
        $login = (string) data_get($item, 'author.login', 'someone');

        return data_get($item, 'author.__typename') === 'Bot' && ! str_ends_with($login, '[bot]') ? "{$login}[bot]" : $login;
    }

    private static function excerpt(string $text): string
    {
        $line = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($line) > 280 ? mb_substr($line, 0, 279) . '…' : $line;
    }

    /**
     * Merges with the head commit the person saw: GitHub answers 409 when the head moved since.
     *
     * @return Outcome
     *
     * @throws GitHubNeedsToken
     */
    public function merge(User $user, string $repoFullName, int $number, string $expectedHeadSha, string $method): array
    {
        return $this->outcome($this->send($user, fn (PendingRequest $client): Response => $client->put("https://api.github.com/repos/{$repoFullName}/pulls/{$number}/merge", ['sha' => $expectedHeadSha, 'merge_method' => $method])));
    }

    /**
     * @return Outcome
     *
     * @throws GitHubNeedsToken
     */
    public function setDraft(User $user, string $pullRequestNodeId, bool $isDraft): array
    {
        $mutation = $isDraft ? 'convertPullRequestToDraft' : 'markPullRequestReadyForReview';
        $response = $this->graphql($user, "mutation(\$id: ID!) { {$mutation}(input: {pullRequestId: \$id}) { pullRequest { isDraft } } }", ['id' => $pullRequestNodeId]);
        $error = $response->json('errors.0.message');

        return ['ok' => $response->successful() && $error === null, 'status' => $response->status(), 'message' => is_string($error) ? $error : null];
    }

    /**
     * @return Outcome
     *
     * @throws GitHubNeedsToken
     */
    public function updateBranch(User $user, string $repoFullName, int $number, string $expectedHeadSha): array
    {
        return $this->outcome($this->send($user, fn (PendingRequest $client): Response => $client->put("https://api.github.com/repos/{$repoFullName}/pulls/{$number}/update-branch", ['expected_head_sha' => $expectedHeadSha])));
    }

    /**
     * @param  list<string>  $logins
     * @return Outcome
     *
     * @throws GitHubNeedsToken
     */
    public function requestReviewers(User $user, string $repoFullName, int $number, array $logins): array
    {
        return $this->outcome($this->send($user, fn (PendingRequest $client): Response => $client->post("https://api.github.com/repos/{$repoFullName}/pulls/{$number}/requested_reviewers", ['reviewers' => $logins])));
    }

    /**
     * Takes back the review request of these people.
     *
     * @param  list<string>  $logins
     * @return Outcome
     *
     * @throws GitHubNeedsToken
     */
    public function removeRequestedReviewers(User $user, string $repoFullName, int $number, array $logins): array
    {
        return $this->outcome($this->send($user, fn (PendingRequest $client): Response => $client->delete("https://api.github.com/repos/{$repoFullName}/pulls/{$number}/requested_reviewers", ['reviewers' => $logins])));
    }

    /**
     * Reacts to a pull request review comment as this person. GitHub answers 201 for a new reaction and 200 with the
     * existing one when the person already reacted the same way, so asking twice is safe.
     *
     * @param  '+1'|'-1'  $content
     * @return array{ok: bool, status: int, message: string|null, id: int|null}
     *
     * @throws GitHubNeedsToken
     */
    public function reactToReviewComment(User $user, string $repoFullName, int $commentId, string $content): array
    {
        $response = $this->send($user, fn (PendingRequest $client): Response => $client->post("https://api.github.com/repos/{$repoFullName}/pulls/comments/{$commentId}/reactions", ['content' => $content]));

        return $this->created($response);
    }

    /**
     * Answers in a review thread, under its first comment.
     *
     * @return array{ok: bool, status: int, message: string|null, id: int|null}
     *
     * @throws GitHubNeedsToken
     */
    public function replyToReviewComment(User $user, string $repoFullName, int $number, int $commentId, string $body): array
    {
        return $this->created($this->send($user, fn (PendingRequest $client): Response => $client->post("https://api.github.com/repos/{$repoFullName}/pulls/{$number}/comments/{$commentId}/replies", ['body' => $body])));
    }

    /**
     * Comments on the pull request itself.
     *
     * @return array{ok: bool, status: int, message: string|null, id: int|null}
     *
     * @throws GitHubNeedsToken
     */
    public function commentOnPullRequest(User $user, string $repoFullName, int $number, string $body): array
    {
        return $this->created($this->send($user, fn (PendingRequest $client): Response => $client->post("https://api.github.com/repos/{$repoFullName}/issues/{$number}/comments", ['body' => $body])));
    }

    /**
     * The id of a comment with exactly this text that the person wrote since then, so a try whose answer got lost is not
     * sent again. Null when there is none.
     *
     * @param  int|null  $threadCommentId  the first comment of the review thread to look in; null for the comments on the pull request itself
     * @param  list<int>  $knownIds  comments that are another reply, also when the words are the same
     *
     * @throws GitHubNeedsToken
     * @throws GitHubRequestFailed
     */
    public function findOwnComment(User $user, string $repoFullName, int $number, string $body, CarbonInterface $since, ?int $threadCommentId, array $knownIds): ?int
    {
        $list = $threadCommentId === null ? 'issues' : 'pulls';
        $response = $this->send($user, fn (PendingRequest $client): Response => $client->get("https://api.github.com/repos/{$repoFullName}/{$list}/{$number}/comments", ['since' => $since->toIso8601ZuluString(), 'per_page' => 100]));

        if (! $response->successful()) {
            throw new GitHubRequestFailed('GitHub did not answer (HTTP ' . $response->status() . ').');
        }

        $own = collect((array) $response->json())->first(fn (mixed $comment): bool => is_array($comment)
            && strcasecmp((string) data_get($comment, 'user.login'), (string) $user->github_login) === 0
            && ($threadCommentId === null || (int) ($comment['in_reply_to_id'] ?? 0) === $threadCommentId)
            && ! in_array((int) ($comment['id'] ?? 0), $knownIds, true)
            && str_replace("\r\n", "\n", trim((string) ($comment['body'] ?? ''))) === str_replace("\r\n", "\n", trim($body)));

        return is_array($own) ? (int) $own['id'] : null;
    }

    /**
     * Takes back one of this person's reactions. A reaction that is already gone counts as removed.
     *
     * @return Outcome
     *
     * @throws GitHubNeedsToken
     */
    public function removeReviewCommentReaction(User $user, string $repoFullName, int $commentId, int $reactionId): array
    {
        $outcome = $this->outcome($this->send($user, fn (PendingRequest $client): Response => $client->delete("https://api.github.com/repos/{$repoFullName}/pulls/comments/{$commentId}/reactions/{$reactionId}")));

        return $outcome['status'] === 404 ? [...$outcome, 'ok' => true] : $outcome;
    }

    /**
     * The value at `$path` in the answer to a GraphQL operation; null when GitHub answered without one. An answer that has
     * the value counts, also when GitHub refused a field beside it.
     *
     * @param  array<string, mixed>  $variables
     *
     * @throws GitHubNeedsToken
     * @throws GitHubRequestFailed
     */
    public function ask(User $user, string $query, array $variables, string $path): mixed
    {
        $response = $this->graphql($user, $query, $variables);
        $json = $response->json();
        $value = data_get($json, "data.{$path}");
        $error = $json['errors'][0] ?? null;

        if ($value === null && ($error !== null || ! $response->successful())) {
            $message = $error['message'] ?? $json['message'] ?? null;
            $type = $error['type'] ?? null;

            throw new GitHubRequestFailed(is_string($message) ? $message : 'GitHub did not answer (HTTP ' . $response->status() . ').', isForbidden: $type === 'FORBIDDEN', type: is_string($type) ? $type : null);
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $variables
     *
     * @throws GitHubNeedsToken
     */
    private function graphql(User $user, string $query, array $variables): Response
    {
        return $this->send($user, fn (PendingRequest $client): Response => $client->post('https://api.github.com/graphql', ['query' => $query, 'variables' => $variables]));
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     *
     * @throws GitHubNeedsToken
     */
    private function send(User $user, callable $call): Response
    {
        $token = $this->tokens->for($user) ?? throw new GitHubNeedsToken;

        try {
            $response = $call(Http::withToken($token)->acceptJson()->timeout(self::TIMEOUT_SECONDS)->withHeaders(['X-GitHub-Api-Version' => '2022-11-28']));
        } catch (ConnectionException) {
            return new Response(new \GuzzleHttp\Psr7\Response(503, [], '{"message":"GitHub did not answer."}'));
        }

        if ($response->status() === 401) {
            $this->tokens->forgetIfStill($user, $token);

            throw new GitHubNeedsToken;
        }

        return $response;
    }

    /**
     * @return array{ok: bool, status: int, message: string|null, id: int|null}
     */
    private function created(Response $response): array
    {
        $id = $response->json('id');

        return [...$this->outcome($response), 'id' => $response->successful() && is_numeric($id) ? (int) $id : null];
    }

    /**
     * @return Outcome
     */
    private function outcome(Response $response): array
    {
        $message = $response->json('message');

        return ['ok' => $response->successful(), 'status' => $response->status(), 'message' => is_string($message) ? $message : null];
    }

    /**
     * @param  list<array{state: string, author: array{login: string}|null}>  $reviews
     * @return list<string>
     */
    private function loginsWithState(array $reviews, string $state): array
    {
        return array_values(array_map(
            fn (array $review): string => (string) ($review['author']['login'] ?? ''),
            array_filter($reviews, fn (array $review): bool => $review['state'] === $state),
        ));
    }
}
