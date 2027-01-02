<?php

namespace App\Channels\GitHub;

use App\Enums\RepositoryPermission;
use App\Exceptions\PullRequestHasNoChanges;
use App\Exceptions\PullRequestReviewRejected;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\User;
use App\Services\RepositoryConfigParser;
use App\Services\TestFailureParser;
use App\Support\ReviewWording;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AppService
{
    /** GitHub gives no more files than this of a comparison, and does not say that it left some out. */
    public const int MAX_COMPARED_FILES = 300;

    /** Enough lines of a job log to hold every failed test of a run. */
    public const int FULL_LOG_LINES = 5000;

    private const int EXCERPT_LINES = 80;

    private const TOKEN_BUFFER_SECONDS = 300;

    /** An installation's accepted permissions change only when an owner accepts or removes one, so a short cache keeps each message from asking again. */
    private const INSTALLATION_PERMISSIONS_CACHE_SECONDS = 600;

    /** Label colours of the `risk: <level>` labels, without the leading `#`. */
    private const RISK_LABEL_COLORS = [
        'high' => 'eb6834',
        'medium' => '2572cc',
        'low' => '1a9e8f',
    ];

    /** The conclusions that stop nothing: GitHub lets a pull request with a skipped or neutral check merge. */
    public const PASSING_CONCLUSIONS = ['success', 'skipped', 'neutral'];

    /**
     * What the agent's `gh` token may do: write issues and pull requests,
     * read the rest. Contents stay read, so the token cannot push or merge.
     */
    private const AGENT_PERMISSIONS = ['actions' => 'read', 'checks' => 'read', 'contents' => 'read', 'issues' => 'write', 'metadata' => 'read', 'pull_requests' => 'write', 'statuses' => 'read'];

    /**
     * Bot login for the configured GitHub App, shaped like `my-app[bot]`.
     *
     * Reads the explicit `GITHUB_APP_BOT_LOGIN` env var when set; otherwise
     * derives it from the App's `slug` (from `GET /app`), and caches a slug
     * GitHub confirmed for a day. When the call fails or returns no slug, it
     * returns the default and remembers the failure for 60 seconds only, so
     * an outage is not hammered and a wrong login does not outlive it.
     */
    public function appBotLogin(): string
    {
        return $this->confirmedAppBotLogin() ?? (string) config('yak.channels.github.app_bot_login');
    }

    /**
     * Whether accounts other than the app's owner may install the app. GitHub shows a private app to nobody who is not
     * signed in. Only a yes is cached, so a person who just made the app public sees it at once. No clear answer counts as
     * a yes: GitHub then tells the person itself.
     */
    public function isPublicApp(string $slug): bool
    {
        if (Cache::has("github-app-public:{$slug}")) {
            return true;
        }

        try {
            $response = Http::connectTimeout(2)->timeout(5)->acceptJson()->get("https://api.github.com/apps/{$slug}");
        } catch (ConnectionException) {
            return true;
        }

        if ($response->successful()) {
            Cache::put("github-app-public:{$slug}", true, now()->addHour());
        }

        return $response->status() !== 404;
    }

    /** The bot login without asking GitHub: the override, the cached slug login, else the default. For request paths. */
    public function knownAppBotLogin(): string
    {
        $explicit = (string) config('yak.channels.github.app_bot_login_override', '');
        $cached = Cache::get('github-app-bot-login');

        return $explicit !== '' ? $explicit : (is_string($cached) && $cached !== '' ? $cached : (string) config('yak.channels.github.app_bot_login'));
    }

    /**
     * The explicit override when set, else the slug-based login GitHub confirmed (cached or fresh),
     * else null. Callers that must not act on a guessed login use this one.
     */
    public function confirmedAppBotLogin(): ?string
    {
        $explicit = (string) config('yak.channels.github.app_bot_login_override', '');
        if ($explicit !== '') {
            return $explicit;
        }

        $cached = Cache::get('github-app-bot-login');
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        if (Cache::has('github-app-bot-login-unconfirmed')) {
            return null;
        }

        try {
            $response = Http::withToken($this->generateJwt())
                ->withHeaders(['Accept' => 'application/vnd.github+json'])
                ->get('https://api.github.com/app');

            $slug = $response->json('slug');

            if (is_string($slug) && $slug !== '') {
                Cache::put('github-app-bot-login', $slug . '[bot]', now()->addDay());

                return $slug . '[bot]';
            }
        } catch (\Throwable) {
            // Treated as unconfirmed below
        }

        Cache::put('github-app-bot-login-unconfirmed', true, now()->addSeconds(60));

        return null;
    }

    /**
     * @param  bool  $isTimeBounded  fail fast (2 s connect, 3 s total) when minting a fresh token, for callers that answer a waiting user
     */
    public function getInstallationToken(int $installationId, bool $isTimeBounded = false): string
    {
        $cached = GitHubInstallationToken::where('installation_id', $installationId)->first();

        if ($cached && ! $cached->isExpired()) {
            return $cached->token;
        }

        return $this->requestInstallationToken($installationId, $isTimeBounded);
    }

    /**
     * Build an HTTP client pre-configured with the installation token and
     * the standard `Accept: application/vnd.github+json` header.
     *
     * Callers chain `->timeout()`, `->get()`, etc. as usual. Centralizes
     * the auth+header setup that the four channel/health/notification
     * sites used to repeat verbatim.
     */
    public function installationClient(int $installationId, bool $isTimeBounded = false): PendingRequest
    {
        return Http::withToken($this->getInstallationToken($installationId, $isTimeBounded))
            ->when($isTimeBounded, fn (PendingRequest $request) => $request->connectTimeout(2)->timeout(3))
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            // GitHub 301s requests for a renamed repository to its new path.
            // Guzzle's default (non-strict) handling replays a redirected
            // POST as a GET, which silently turns a write into a no-op —
            // fail loudly instead so a stale name is visible.
            ->withOptions(['allow_redirects' => ['strict' => true]]);
    }

    /**
     * @return array<int, array{id: int, full_name: string, name: string, description: ?string, default_branch: string, clone_url: string, pushed_at: ?string, private: bool, language: ?string, archived: bool}>
     */
    public function listInstallationRepositories(int $installationId): array
    {
        $token = $this->getInstallationToken($installationId);

        $repos = [];
        $page = 1;

        do {
            $response = Http::withToken($token)
                ->withHeaders(['Accept' => 'application/vnd.github+json'])
                ->get('https://api.github.com/installation/repositories', [
                    'per_page' => 100,
                    'page' => $page,
                ])
                ->throw();

            $data = $response->json();
            $fetched = $data['repositories'] ?? [];

            foreach ($fetched as $repo) {
                $repos[] = [
                    'id' => (int) $repo['id'],
                    'full_name' => $repo['full_name'],
                    'name' => $repo['name'],
                    'description' => $repo['description'] ?? null,
                    'default_branch' => $repo['default_branch'],
                    'clone_url' => $repo['clone_url'],
                    'pushed_at' => $repo['pushed_at'] ?? null,
                    'private' => (bool) ($repo['private'] ?? false),
                    'language' => $repo['language'] ?? null,
                    'archived' => (bool) ($repo['archived'] ?? false),
                ];
            }

            $total = $data['total_count'] ?? 0;
            $page++;
        } while (count($repos) < $total);

        // Sort by pushed_at desc; null pushed_at falls to the end.
        usort($repos, function (array $a, array $b): int {
            if ($a['pushed_at'] === $b['pushed_at']) {
                return 0;
            }
            if ($a['pushed_at'] === null) {
                return 1;
            }
            if ($b['pushed_at'] === null) {
                return -1;
            }

            return $b['pushed_at'] <=> $a['pushed_at'];
        });

        return $repos;
    }

    /**
     * Detect which CI system a repository uses by probing for config files.
     *
     * Returns 'drone' if .drone.yml is committed, 'github_actions' if
     * .github/workflows/ contains at least one file, or 'none' otherwise.
     */
    public function detectCiSystem(int $installationId, string $repoSlug): string
    {
        $token = $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId));

        $drone = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->get("https://api.github.com/repos/{$repoSlug}/contents/.drone.yml");

        if ($drone->successful()) {
            return 'drone';
        }

        $workflows = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->get("https://api.github.com/repos/{$repoSlug}/contents/.github/workflows");

        if ($workflows->successful()) {
            $entries = $workflows->json();
            if (is_array($entries) && count($entries) > 0) {
                return 'github_actions';
            }
        }

        return 'none';
    }

    /**
     * The workflow files of a commit, as path => blob SHA. Empty when the commit has none. Any other failure throws.
     *
     * @return array<string, string>
     */
    public function workflowFiles(int $installationId, string $repoSlug, string $ref): array
    {
        $response = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
            ->get("https://api.github.com/repos/{$repoSlug}/contents/.github/workflows", ['ref' => $ref]);

        if ($response->status() === 404 && $response->json('message') === 'Not Found') {
            return [];
        }

        $files = [];

        foreach ((array) $response->throw()->json() as $entry) {
            if (($entry['type'] ?? null) === 'file' && preg_match('/\.ya?ml$/', (string) $entry['name']) === 1) {
                $files[(string) $entry['path']] = (string) $entry['sha'];
            }
        }

        return $files;
    }

    /**
     * Fetch a single repository's metadata (description, topics, etc.) from GitHub.
     *
     * @return array{id: ?int, full_name: ?string, name: ?string, clone_url: ?string, description: ?string, topics: array<int, string>, private: bool, language: ?string, default_branch: ?string, pushed_at: ?string}|null
     */
    public function getRepository(int $installationId, string $repoSlug, bool $isTimeBounded = false): ?array
    {
        $token = $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId), $isTimeBounded);

        $response = Http::withToken($token)
            ->when($isTimeBounded, fn (PendingRequest $request) => $request->connectTimeout(2)->timeout(3))
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->get("https://api.github.com/repos/{$repoSlug}");

        if (! $response->successful()) {
            return null;
        }

        return [
            'id' => $response->json('id'),
            'full_name' => $response->json('full_name'),
            'name' => $response->json('name'),
            'clone_url' => $response->json('clone_url'),
            'description' => $response->json('description'),
            'topics' => $response->json('topics', []),
            'private' => (bool) $response->json('private', false),
            'language' => $response->json('language'),
            'default_branch' => $response->json('default_branch'),
            'pushed_at' => $response->json('pushed_at'),
        ];
    }

    /**
     * The installation that covers the repository: the one in the config, the one that Yak stored for the repository, or
     * the one on the account of a person on Yak. The stored one counts also after its owner disconnected GitHub. Null when the app is not installed there, or only a stranger installed it. An installation token reads every public
     * repository, so only the app's own answer (`GET /repos/{repo}/installation`) tells.
     *
     * @return array{id: int, accountId: int}|null
     */
    public function installationCovering(string $repoSlug): ?array
    {
        $response = Http::withToken($this->generateJwt())
            ->connectTimeout(2)->timeout(3)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->get("https://api.github.com/repos/{$repoSlug}/installation");
        $installationId = (int) $response->json('id');
        $accountId = (int) $response->json('account.id');

        if (! $response->successful() || $installationId === 0) {
            return null;
        }

        return in_array($installationId, [(int) config('yak.channels.github.installation_id'), Repository::installationIdFor($repoSlug)], true) || User::query()->where('github_id', $accountId)->exists()
            ? ['id' => $installationId, 'accountId' => $accountId]
            : null;
    }

    /**
     * The `visibility` of a repository (`public`, `private` or `internal`); the boolean `private`
     * field when GitHub sends no visibility, null when GitHub does not answer or says neither.
     */
    public function getRepositoryVisibility(int $installationId, string $repoSlug): ?string
    {
        $response = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId), isTimeBounded: true)
            ->get("https://api.github.com/repos/{$repoSlug}");

        if (! $response->successful()) {
            return null;
        }

        $visibility = $response->json('visibility');

        if (is_string($visibility)) {
            return $visibility;
        }

        $isPrivate = $response->json('private');

        return is_bool($isPrivate) ? ($isPrivate ? 'private' : 'public') : null;
    }

    /**
     * Render GitHub-flavoured Markdown in a repository's context. Images
     * uploaded to a private repository appear in the result as signed
     * `private-user-images` URLs that load without a GitHub session for
     * about five minutes, including uploads no longer in the live PR body.
     */
    public function renderMarkdown(int $installationId, string $repoSlug, string $markdown, bool $isTimeBounded = false): ?string
    {
        $token = $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId), $isTimeBounded);

        $response = Http::withToken($token)
            ->when($isTimeBounded, fn (PendingRequest $request) => $request->connectTimeout(2)->timeout(3))
            ->post('https://api.github.com/markdown', [
                'text' => $markdown,
                'mode' => 'gfm',
                'context' => $repoSlug,
            ]);

        if (! $response->successful()) {
            return null;
        }

        return $response->body();
    }

    /**
     * Fetch a repository's current GitHub identity.
     *
     * Accepts a possibly-stale `owner/name`: GitHub redirects requests for a
     * renamed repository to its current path, so the response reports where
     * the repository lives now, along with the id that never changes.
     *
     * @return array{id: int, full_name: string, clone_url: ?string}|null
     */
    public function getRepositoryIdentity(int $installationId, string $repoSlug): ?array
    {
        $response = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
            ->get("https://api.github.com/repos/{$repoSlug}");

        if (! $response->successful()) {
            return null;
        }

        $id = $response->json('id');
        $fullName = $response->json('full_name');

        if (! is_numeric($id) || ! is_string($fullName) || $fullName === '') {
            return null;
        }

        $cloneUrl = $response->json('clone_url');

        return [
            'id' => (int) $id,
            'full_name' => $fullName,
            'clone_url' => is_string($cloneUrl) && $cloneUrl !== '' ? $cloneUrl : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $prData
     * @return array<string, mixed>
     */
    public function createPullRequest(int $installationId, string $repoSlug, array $prData, #[\SensitiveParameter] ?string $userToken = null): array
    {
        $this->refuseEmptyPullRequest($installationId, $repoSlug, $prData);

        $response = Http::withToken($userToken ?? $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId)))
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->withOptions(['allow_redirects' => ['strict' => true]])
            ->post("https://api.github.com/repos/{$repoSlug}/pulls", $prData);

        if ($userToken !== null && in_array($response->status(), [401, 403, 404], true)) {
            $response->throw();
        }

        /** @var array<string, mixed> */
        return $response->json();
    }

    /**
     * Open a pull request, throwing a RequestException on a non-2xx answer so
     * the caller sees GitHub's status and message.
     *
     * @param  array<string, mixed>  $prData
     * @return array<string, mixed>
     */
    public function openPullRequest(int $installationId, string $repoSlug, array $prData, #[\SensitiveParameter] ?string $userToken = null): array
    {
        $this->refuseEmptyPullRequest($installationId, $repoSlug, $prData);

        $client = $userToken === null
            ? $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
            : Http::withToken($userToken)->withHeaders(['Accept' => 'application/vnd.github+json'])->withOptions(['allow_redirects' => ['strict' => true]]);

        /** @var array<string, mixed> */
        return $client
            ->post("https://api.github.com/repos/{$repoSlug}/pulls", $prData)
            ->throw()
            ->json();
    }

    /**
     * Throws when the head branch changes no file against the base, so no caller can open an empty pull request.
     * A compare GitHub cannot answer is left to the pull request call itself.
     *
     * @param  array<string, mixed>  $prData
     *
     * @throws PullRequestHasNoChanges
     */
    private function refuseEmptyPullRequest(int $installationId, string $repoSlug, array $prData): void
    {
        $base = (string) ($prData['base'] ?? '');
        $head = (string) ($prData['head'] ?? '');

        if ($base === '' || $head === '') {
            return;
        }

        $response = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
            ->get('https://api.github.com/repos/' . $repoSlug . '/compare/' . self::encodeRef($base) . '...' . self::encodeRef($head));

        if ($response->successful() && $response->json('files') === []) {
            throw PullRequestHasNoChanges::for($head, $base);
        }
    }

    /**
     * Return the first open PR whose head is the given branch, or null.
     * Used to keep PR creation idempotent — a follow-up pushes to an
     * existing branch, so a PR already exists.
     *
     * @return array<string, mixed>|null
     */
    public function findOpenPullRequestForBranch(int $installationId, string $repoSlug, string $branch): ?array
    {
        $token = $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId));
        $owner = explode('/', $repoSlug)[0];

        $response = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->get("https://api.github.com/repos/{$repoSlug}/pulls", [
                'head' => "{$owner}:{$branch}",
                'state' => 'open',
            ]);

        /** @var array<int, array<string, mixed>> $prs */
        $prs = $response->successful() ? $response->json() : [];

        return $prs[0] ?? null;
    }

    /**
     * Like findOpenPullRequestForBranch, but any failed answer throws, so a caller never mistakes an outage or a
     * rate limit for a branch without a pull request.
     *
     * @return array<string, mixed>|null
     */
    public function findOpenPullRequestForBranchOrFail(int $installationId, string $repoSlug, string $branch, bool $isTimeBounded = false): ?array
    {
        $owner = explode('/', $repoSlug)[0];

        /** @var array<int, array<string, mixed>> $pullRequests */
        $pullRequests = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId), $isTimeBounded)
            ->get("https://api.github.com/repos/{$repoSlug}/pulls", ['head' => "{$owner}:{$branch}", 'state' => 'open'])
            ->throw()
            ->json();

        return $pullRequests[0] ?? null;
    }

    /**
     * Returns whether GitHub accepted the comment; callers that care whether
     * it landed check the result, other callers may ignore it.
     */
    public function commentOnPullRequest(int $installationId, string $repoSlug, int $prNumber, string $body): bool
    {
        $token = $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId));

        $response = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->post("https://api.github.com/repos/{$repoSlug}/issues/{$prNumber}/comments", [
                'body' => $body,
            ]);

        return $response->successful();
    }

    /**
     * Like commentOnPullRequest, but a non-2xx response throws.
     */
    public function commentOnPullRequestOrFail(int $installationId, string $repoSlug, int $prNumber, string $body): void
    {
        Http::withToken($this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId)))
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->post("https://api.github.com/repos/{$repoSlug}/issues/{$prNumber}/comments", ['body' => $body])
            ->throw();
    }

    /**
     * Returns the id GitHub assigns to the reaction, or null when the call
     * fails, so a caller can remove the reaction again later.
     */
    public function addReaction(int $installationId, string $repoSlug, int $commentId, string $content, bool $isReviewComment = false): ?int
    {
        $token = $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId));

        $path = $isReviewComment
            ? "https://api.github.com/repos/{$repoSlug}/pulls/comments/{$commentId}/reactions"
            : "https://api.github.com/repos/{$repoSlug}/issues/comments/{$commentId}/reactions";

        $response = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->post($path, [
                'content' => $content,
            ]);

        if (! $response->successful()) {
            return null;
        }

        $id = $response->json('id');

        return is_int($id) ? $id : null;
    }

    public function addIssueReaction(int $installationId, string $repoSlug, int $issueNumber, string $content): void
    {
        $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))->post("https://api.github.com/repos/{$repoSlug}/issues/{$issueNumber}/reactions", ['content' => $content]);
    }

    public function removeReaction(int $installationId, string $repoSlug, int $commentId, int $reactionId, bool $isReviewComment = false): void
    {
        $token = $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId));

        $path = $isReviewComment
            ? "https://api.github.com/repos/{$repoSlug}/pulls/comments/{$commentId}/reactions/{$reactionId}"
            : "https://api.github.com/repos/{$repoSlug}/issues/comments/{$commentId}/reactions/{$reactionId}";

        Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->delete($path);
    }

    /**
     * React to a GraphQL node, such as a review summary that has no REST
     * reactions endpoint. Returns whether GitHub accepted the reaction; a
     * failure never throws. $content is a ReactionContent value, e.g. EYES.
     */
    public function addNodeReaction(int $installationId, string $nodeId, string $content): bool
    {
        return $this->mutateNodeReaction($installationId, 'addReaction', $nodeId, $content);
    }

    public function removeNodeReaction(int $installationId, string $nodeId, string $content): bool
    {
        return $this->mutateNodeReaction($installationId, 'removeReaction', $nodeId, $content);
    }

    private function mutateNodeReaction(int $installationId, string $mutation, string $nodeId, string $content): bool
    {
        $query = "mutation(\$subjectId: ID!, \$content: ReactionContent!) { {$mutation}(input: {subjectId: \$subjectId, content: \$content}) { reaction { id } } }";

        try {
            $response = Http::withToken($this->getInstallationToken($installationId))
                ->withHeaders(['Accept' => 'application/vnd.github+json'])
                ->post('https://api.github.com/graphql', [
                    'query' => $query,
                    'variables' => ['subjectId' => $nodeId, 'content' => $content],
                ]);
        } catch (\Throwable) {
            return false;
        }

        return $response->successful() && empty($response->json('errors'));
    }

    /**
     * Whether GitHub asks for an approval before a pull request may merge, and how many the base branch wants. The
     * count is null where GitHub does not show the rule to the app.
     *
     * @return array{decision: 'review_required'|'approved'|'changes_requested'|'none', requiredApprovals: ?int}|null null when GitHub gives no answer
     */
    public function reviewDecision(int $installationId, string $repoFullName, int $number): ?array
    {
        [$owner, $name] = explode('/', $repoFullName, 2) + [1 => ''];
        $response = $this->installationClient(Repository::installationIdFor($repoFullName, $installationId))->post('https://api.github.com/graphql', [
            'query' => 'query($owner: String!, $name: String!, $number: Int!) { repository(owner: $owner, name: $name) { pullRequest(number: $number) { reviewDecision baseRef { branchProtectionRule { requiredApprovingReviewCount } } } } }',
            'variables' => ['owner' => $owner, 'name' => $name, 'number' => $number],
        ]);
        $pullRequest = $response->json('data.repository.pullRequest');

        if (! $response->successful() || ! is_array($pullRequest) || ! array_key_exists('reviewDecision', $pullRequest)) {
            return null;
        }

        return [
            'decision' => match ($pullRequest['reviewDecision']) {
                'REVIEW_REQUIRED' => 'review_required',
                'APPROVED' => 'approved',
                'CHANGES_REQUESTED' => 'changes_requested',
                default => 'none',
            },
            'requiredApprovals' => data_get($pullRequest, 'baseRef.branchProtectionRule.requiredApprovingReviewCount'),
        ];
    }

    /**
     * Resolve a review thread by its GraphQL node id. Returns whether GitHub accepted it; a failure never throws.
     */
    public function resolveReviewThread(int $installationId, string $threadId): bool
    {
        try {
            $response = Http::withToken($this->getInstallationToken($installationId))
                ->withHeaders(['Accept' => 'application/vnd.github+json'])
                ->post('https://api.github.com/graphql', [
                    'query' => 'mutation($threadId: ID!) { resolveReviewThread(input: {threadId: $threadId}) { thread { id } } }',
                    'variables' => ['threadId' => $threadId],
                ]);
        } catch (\Throwable) {
            return false;
        }

        return $response->successful() && empty($response->json('errors'));
    }

    /**
     * Resolves the review threads that hold any of these comments, skipping threads already resolved, with one
     * lookup of the pull request's threads. Never throws: a failure is logged and the threads stay as they are.
     *
     * @param  list<int>  $commentIds  GitHub database ids of comments in the threads
     */
    public function resolveReviewThreadsOf(int $installationId, string $repoSlug, int $prNumber, array $commentIds): void
    {
        if ($commentIds === []) {
            return;
        }

        try {
            foreach ($this->listReviewThreads($installationId, $repoSlug, $prNumber) as $thread) {
                if (! $thread['is_resolved'] && array_intersect($commentIds, $thread['comment_database_ids']) !== []
                    && ! $this->resolveReviewThread(Repository::installationIdFor($repoSlug, $installationId), $thread['thread_id'])) {
                    Log::warning("Could not resolve review thread {$thread['thread_id']} on {$repoSlug}#{$prNumber}");
                }
            }
        } catch (\Throwable $exception) {
            Log::warning("Could not resolve review threads on {$repoSlug}#{$prNumber}: {$exception->getMessage()}");
        }
    }

    /**
     * Ask the given users to review the PR again. GitHub answers 422 when a
     * login is the PR author or lacks access; the caller decides whether
     * that is worth more than a warning.
     *
     * @param  array<int, string>  $logins
     */
    public function requestReviewers(int $installationId, string $repoSlug, int $prNumber, array $logins): void
    {
        $token = $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId));

        $response = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->post("https://api.github.com/repos/{$repoSlug}/pulls/{$prNumber}/requested_reviewers", [
                'reviewers' => array_values($logins),
            ]);

        if (! $response->successful()) {
            throw new \RuntimeException(sprintf(
                'GitHub rejected review request (status %d): %s',
                $response->status(),
                (string) $response->body(),
            ));
        }
    }

    /**
     * @param  array<int, string>  $labels
     */
    public function addLabels(int $installationId, string $repoSlug, int $prNumber, array $labels): void
    {
        $token = $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId));

        Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->post("https://api.github.com/repos/{$repoSlug}/issues/{$prNumber}/labels", [
                'labels' => $labels,
            ]);
    }

    /**
     * Takes one label off a pull request or issue. A label that is already gone counts as removed.
     */
    public function removeLabel(int $installationId, string $repoSlug, int $number, string $label): void
    {
        $response = Http::withToken($this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId)))
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->delete("https://api.github.com/repos/{$repoSlug}/issues/{$number}/labels/" . rawurlencode($label));

        if (! $response->successful() && $response->status() !== 404) {
            throw new \RuntimeException(sprintf('GitHub rejected label removal (status %d)', $response->status()));
        }
    }

    /**
     * Assign the login to the PR when GitHub says it can be assigned in the
     * repository. Returns whether the assignee request was sent.
     */
    public function assignIfAllowed(int $installationId, string $repoSlug, int $prNumber, string $login): bool
    {
        $token = $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId));

        $check = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->get('https://api.github.com/repos/' . $repoSlug . '/assignees/' . rawurlencode($login));

        if ($check->status() !== 204) {
            return false;
        }

        Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->post("https://api.github.com/repos/{$repoSlug}/issues/{$prNumber}/assignees", [
                'assignees' => [$login],
            ]);

        return true;
    }

    /**
     * Leave the PR with exactly one `risk: <level>` label, or none when the
     * level is null. Other labels are untouched. Throws when the current
     * labels cannot be read or an old one cannot be removed, before the new one goes on.
     */
    public function replaceRiskLabel(int $installationId, string $repoSlug, int $prNumber, ?string $level): void
    {
        $token = $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId));
        $labelsUrl = "https://api.github.com/repos/{$repoSlug}/issues/{$prNumber}/labels";
        $wanted = $level === null ? null : 'risk: ' . $level;

        $current = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->get($labelsUrl)
            ->throw();

        $names = array_column((array) $current->json(), 'name');

        if ($wanted !== null && ! in_array($wanted, $names, true)) {
            // A 422 means the label exists already.
            Http::withToken($token)
                ->withHeaders(['Accept' => 'application/vnd.github+json'])
                ->post("https://api.github.com/repos/{$repoSlug}/labels", [
                    'name' => $wanted,
                    'color' => self::RISK_LABEL_COLORS[$level],
                ]);
        }

        foreach ($names as $name) {
            if (str_starts_with((string) $name, 'risk: ') && $name !== $wanted) {
                $this->removeLabel($installationId, $repoSlug, $prNumber, (string) $name);
            }
        }

        if ($wanted !== null && ! in_array($wanted, $names, true)) {
            $this->addLabels($installationId, $repoSlug, $prNumber, [$wanted]);
        }
    }

    /**
     * Fetch the output text of failed check runs for a commit.
     *
     * GitHub's check_suite webhook payload doesn't include failure details
     * directly — they live on individual check_runs. This assembles a
     * human-readable summary suitable for an agent retry prompt.
     */
    public function getFailedCheckRunOutput(int $installationId, string $repoSlug, string $commitSha): ?string
    {
        $token = $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId));

        $response = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->get("https://api.github.com/repos/{$repoSlug}/commits/{$commitSha}/check-runs", [
                'per_page' => 100,
            ]);

        if (! $response->successful()) {
            return null;
        }

        /** @var array<int, array{id: int, name: string, conclusion: ?string, html_url: string, app?: array{slug?: string}, output?: array{title?: ?string, summary?: ?string, text?: ?string}}> $runs */
        $runs = $this->withoutReviewCheck((array) $response->json('check_runs', []));

        $sections = [];
        foreach ($runs as $run) {
            // Every conclusion that keeps a check from passing gets a heading, so the names cover all of them.
            if (! in_array($run['conclusion'] ?? null, ['failure', 'cancelled', 'timed_out', 'action_required', 'startup_failure'], true)) {
                continue;
            }

            $parts = ["## {$run['name']} ({$run['html_url']})"];
            $output = $run['output'] ?? [];

            if (! empty($output['title'])) {
                $parts[] = "**{$output['title']}**";
            }
            if (! empty($output['summary'])) {
                $parts[] = $output['summary'];
            }
            if (! empty($output['text'])) {
                $parts[] = $output['text'];
            }

            if (($run['app']['slug'] ?? null) === 'github-actions') {
                $log = $this->getJobLogExcerpt($installationId, $repoSlug, (int) $run['id'], self::FULL_LOG_LINES);

                if ($log !== null) {
                    $excerpt = implode("\n", array_slice(explode("\n", $log), -self::EXCERPT_LINES));
                    $failed = fn (string $text): array => array_column(app(TestFailureParser::class)->parse($text), 'test');
                    // A long run prints its first failures far above the excerpt, and whoever compares failures needs every name.
                    $earlier = array_unique(array_diff($failed($log), $failed($excerpt)));

                    $parts[] = "Job log excerpt:\n\n{$excerpt}";

                    // After the excerpt, because a prompt cuts a long output at its end and the error matters more.
                    if ($earlier !== []) {
                        $parts[] = "Failed earlier in the log:\n\n" . implode("\n", array_map(fn (string $test): string => "   FAILED  {$test}", $earlier));
                    }
                }
            }

            $sections[] = implode("\n\n", $parts);
        }

        return empty($sections) ? null : implode("\n\n---\n\n", $sections);
    }

    /**
     * The id, name, conclusion, duration and GitHub page of every check run on a commit. For a GitHub Actions job the id
     * is the job's.
     *
     * @return list<array{id: int, isActionsJob: bool, name: string, conclusion: ?string, durationSeconds: ?int, url: ?string}>
     */
    public function getCheckRunSummaries(int $installationId, string $repoSlug, string $commitSha, bool $isTimeBounded = false): array
    {
        $response = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId), $isTimeBounded)
            ->get("https://api.github.com/repos/{$repoSlug}/commits/{$commitSha}/check-runs", ['per_page' => 100]);

        if (! $response->successful()) {
            return [];
        }

        $summaries = [];

        foreach ($this->withoutReviewCheck((array) $response->json('check_runs', [])) as $run) {
            $started = isset($run['started_at']) ? strtotime((string) $run['started_at']) : false;
            $completed = isset($run['completed_at']) ? strtotime((string) $run['completed_at']) : false;

            $summaries[] = [
                'id' => (int) ($run['id'] ?? 0),
                'isActionsJob' => ($run['app']['slug'] ?? null) === 'github-actions',
                'name' => (string) ($run['name'] ?? ''),
                'conclusion' => $run['conclusion'] ?? null,
                'durationSeconds' => $started !== false && $completed !== false ? max(0, $completed - $started) : null,
                'url' => $run['html_url'] ?? null,
            ];
        }

        return $summaries;
    }

    /**
     * The newest check run per name on a ref (a branch name or a commit sha). Throws when GitHub
     * cannot be reached or refuses the request, so the caller can tell "no check
     * runs" apart from "could not find out".
     *
     * @param  bool  $isTimeBounded  fail fast (2 s connect, 3 s total), for callers that answer a waiting user
     * @return list<array{name: string, status: ?string, conclusion: ?string, url: ?string, startedAt: ?string, completedAt: ?string, title: ?string}>
     */
    public function listCheckRuns(int $installationId, string $repoSlug, string $ref, bool $isTimeBounded = false): array
    {
        $runs = $this->withoutReviewCheck((array) $this->installationClient(Repository::installationIdFor($repoSlug, $installationId), $isTimeBounded)
            ->get("https://api.github.com/repos/{$repoSlug}/commits/{$ref}/check-runs", ['per_page' => 100])
            ->throw()
            ->json('check_runs', []));

        $newestByName = [];

        foreach ((array) $runs as $run) {
            $name = (string) ($run['name'] ?? '');

            if (! isset($newestByName[$name]) || $this->checkRunSortKey($run) > $this->checkRunSortKey($newestByName[$name])) {
                $newestByName[$name] = $run;
            }
        }

        return array_values(array_map(fn (array $run): array => [
            'name' => (string) ($run['name'] ?? ''),
            'status' => $run['status'] ?? null,
            'conclusion' => $run['conclusion'] ?? null,
            'url' => $run['html_url'] ?? null,
            'startedAt' => $run['started_at'] ?? null,
            'completedAt' => $run['completed_at'] ?? null,
            'title' => ($title = $run['output']['title'] ?? null) !== null && $title !== '' ? (string) $title : null,
        ], $newestByName));
    }

    /**
     * Orders check runs of the same name: a run that has not started counts as the newest because it is pending.
     *
     * @param  array<string, mixed>  $run
     * @return array{int, int}
     */
    private function checkRunSortKey(array $run): array
    {
        $startedAt = $run['started_at'] ?? null;

        if ($startedAt === null && ($run['status'] ?? null) !== 'completed') {
            return [PHP_INT_MAX, (int) ($run['id'] ?? 0)];
        }

        $timestamp = strtotime((string) ($startedAt ?? $run['completed_at'] ?? ''));

        return [$timestamp === false ? 0 : $timestamp, (int) ($run['id'] ?? 0)];
    }

    /**
     * The lines of a GitHub Actions job log leading up to its failure.
     *
     * Actions leaves the check run's output empty, so the log is the only
     * place the actual assertion or error lives. The excerpt ends at the
     * first `##[error]` line, because cleanup steps that run after a failure
     * push the useful output away from the end of the log. Each line's
     * timestamp prefix is dropped to save prompt space.
     */
    public function getJobLogExcerpt(int $installationId, string $repoSlug, int $jobId, int $maxLines = self::EXCERPT_LINES, int $timeoutSeconds = 30): ?string
    {
        $response = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
            ->timeout($timeoutSeconds)
            ->get("https://api.github.com/repos/{$repoSlug}/actions/jobs/{$jobId}/logs");

        if (! $response->successful() || trim($response->body()) === '') {
            return null;
        }

        $lines = array_map(
            fn (string $line): string => (string) preg_replace('/^\d{4}-\d{2}-\d{2}T[\d:.]+Z /', '', rtrim($line, "\r")),
            explode("\n", $response->body()),
        );

        foreach ($lines as $index => $line) {
            if (str_starts_with($line, '##[error]')) {
                $lines = array_slice($lines, 0, $index + 1);
                break;
            }
        }

        $excerpt = array_slice($lines, -$maxLines);

        return trim(implode("\n", $excerpt)) === '' ? null : implode("\n", $excerpt);
    }

    /**
     * Workflow runs triggered for a commit.
     *
     * @return array<int, array{id: int, name: string, status: string, conclusion: ?string, run_attempt: int}>
     */
    public function listWorkflowRunsForCommit(int $installationId, string $repoSlug, string $commitSha): array
    {
        $response = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
            ->get("https://api.github.com/repos/{$repoSlug}/actions/runs", [
                'head_sha' => $commitSha,
                'per_page' => 100,
            ]);

        if (! $response->successful()) {
            return [];
        }

        /** @var array<int, array{id: int, name: string, status: string, conclusion: ?string, run_attempt: int}> $runs */
        $runs = $response->json('workflow_runs', []);

        return $runs;
    }

    /**
     * The workflow runs for the commit the base repository's branch points at
     * right now. The head SHA comes from the repository itself, never from the
     * runs, and only runs of that exact commit that were started by this
     * repository count, so a fork's branch of the same name or a run for an
     * older commit can never stand in for the head. A branch that does not
     * exist has no runs. Throws when GitHub cannot be reached or refuses the
     * request, so the caller can tell "no runs" apart from "could not find out".
     *
     * A run in `waiting` needs a person to approve its environment, which may never happen. It is left out when the
     * commit has other runs, so theirs is the answer; alone it stays, because then nothing else checked the commit.
     *
     * @param  bool  $isTimeBounded  fail fast (2 s connect, 3 s total), for callers that answer a waiting user or run in a short job
     * @return list<array{id: int, check_suite_id: int, workflow_id: int, head_sha: string, status: ?string, conclusion: ?string, run_started_at: ?string}>
     */
    public function latestCommitWorkflowRunsForBranch(int $installationId, string $repoSlug, string $branch, bool $isTimeBounded = false): array
    {
        $headSha = $this->findBranchHeadSha($installationId, $repoSlug, $branch, $isTimeBounded);

        if ($headSha === null) {
            return [];
        }

        $client = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId), $isTimeBounded);

        /** @var array<int, array{id?: int, check_suite_id?: int, workflow_id?: int, head_sha?: string, status?: string|null, conclusion?: string|null, run_started_at?: string|null, updated_at?: string|null, head_repository?: array{full_name?: string}|null}> $runs */
        $runs = $client
            ->get("https://api.github.com/repos/{$repoSlug}/actions/runs", [
                'branch' => $branch,
                'head_sha' => $headSha,
                // shortcut: one page of 100 runs, the most GitHub gives; read more pages when a commit starts more runs.
                'per_page' => 100,
            ])
            ->throw()
            ->json('workflow_runs', []);

        $ownRuns = array_filter($runs, function (array $run) use ($headSha, $repoSlug): bool {
            $headRepository = $run['head_repository']['full_name'] ?? null;

            return ($run['head_sha'] ?? '') === $headSha
                && ($headRepository === null || strcasecmp($headRepository, $repoSlug) === 0);
        });
        $ownRuns = $this->withCheckSuites($client, $repoSlug, $branch, $headSha, $ownRuns, array_column(array_diff_key($runs, $ownRuns), 'check_suite_id'));
        $runsWithoutApproval = array_filter($ownRuns, fn (array $run): bool => ($run['status'] ?? null) !== 'waiting');

        return array_values(array_map(
            fn (array $run): array => [
                'id' => (int) ($run['id'] ?? 0),
                'check_suite_id' => (int) ($run['check_suite_id'] ?? 0),
                'workflow_id' => (int) ($run['workflow_id'] ?? 0),
                'head_sha' => $headSha,
                'status' => $run['status'] ?? null,
                'conclusion' => $run['conclusion'] ?? null,
                'run_started_at' => $run['run_started_at'] ?? null,
            ],
            $runsWithoutApproval === [] ? $ownRuns : $runsWithoutApproval,
        ));
    }

    /**
     * GitHub's list of workflow runs can lag minutes behind: it leaves out runs of a new commit and shows finished ones
     * as running. The check suites of the commit are current and each run has its own, so the newer answer counts.
     *
     * A suite does not say which repository its commit came from, so its run must: a fork can use the same branch name and
     * commit. While no job names the run of a suite, the suite can only make the commit wait, with the run and workflow id 0.
     *
     * @param  array<int, array{id?: int, check_suite_id?: int, workflow_id?: int, head_sha?: string, status?: string|null, conclusion?: string|null, run_started_at?: string|null, updated_at?: string|null}>  $runs
     * @param  list<int>  $foreignSuiteIds  the suites of listed runs that are not about this branch of the repository
     * @return array<int, array{id?: int, check_suite_id?: int, workflow_id?: int, head_sha?: string, status?: string|null, conclusion?: string|null, run_started_at?: string|null, updated_at?: string|null}>
     */
    private function withCheckSuites(PendingRequest $client, string $repoSlug, string $branch, string $commitSha, array $runs, array $foreignSuiteIds): array
    {
        /** @var array<int, array{id: int, status?: string|null, conclusion?: string|null, head_branch?: string|null, created_at?: string|null, updated_at?: string|null, app?: array{slug?: string}|null}> $suites */
        $suites = $client->get("https://api.github.com/repos/{$repoSlug}/commits/{$commitSha}/check-suites", ['per_page' => 100])
            ->throw()
            ->json('check_suites', []);
        $runIds = null;

        foreach ($suites as $suite) {
            if (($suite['app']['slug'] ?? null) !== 'github-actions' || ($suite['head_branch'] ?? null) !== $branch || in_array($suite['id'], $foreignSuiteIds, true)) {
                continue;
            }

            $answer = ['status' => $suite['status'] ?? null, 'conclusion' => $suite['conclusion'] ?? null];
            $listed = array_find_key($runs, fn (array $run): bool => ($run['check_suite_id'] ?? null) === $suite['id']);

            if ($listed !== null) {
                // Only the list says that a run waits for an approval.
                if (($runs[$listed]['status'] ?? null) !== 'waiting' && ($suite['updated_at'] ?? '') >= ($runs[$listed]['updated_at'] ?? '')) {
                    $runs[$listed] = [...$runs[$listed], ...$answer];
                }

                continue;
            }

            $origin = Cache::get("github-suite-origin:{$suite['id']}");

            if ($origin === null) {
                $runIds ??= $this->workflowRunIdsBySuite($client, $repoSlug, $commitSha);
                $origin = isset($runIds[$suite['id']]) ? $this->workflowRunOrigin($client, $repoSlug, $suite['id'], $runIds[$suite['id']]) : null;
            }

            if ($origin === null && $answer['status'] === 'completed') {
                if (in_array($answer['conclusion'], self::PASSING_CONCLUSIONS, true)) {
                    continue;
                }

                throw new \RuntimeException("GitHub does not say which repository check suite {$suite['id']} of {$repoSlug} belongs to.");
            }

            if ($origin === null || strcasecmp($origin['repository'], $repoSlug) === 0) {
                $runs[] = ['id' => $origin['id'] ?? 0, 'check_suite_id' => $suite['id'], 'workflow_id' => $origin['workflow_id'] ?? 0, ...$answer, 'run_started_at' => $suite['created_at'] ?? null];
            }
        }

        return $runs;
    }

    /**
     * The run of a check suite and the repository its commit came from, which never change.
     *
     * @return array{id: int, workflow_id: int, repository: string}
     */
    private function workflowRunOrigin(PendingRequest $client, string $repoSlug, int $suiteId, int $runId): array
    {
        $run = $client->get("https://api.github.com/repos/{$repoSlug}/actions/runs/{$runId}")->throw();
        $origin = ['id' => $runId, 'workflow_id' => (int) $run->json('workflow_id'), 'repository' => (string) $run->json('head_repository.full_name')];
        Cache::put("github-suite-origin:{$suiteId}", $origin, now()->addDay());

        return $origin;
    }

    /**
     * @return array<int, int>
     */
    private function workflowRunIdsBySuite(PendingRequest $client, string $repoSlug, string $commitSha): array
    {
        $ids = [];
        // shortcut: one page of 100 jobs, the most GitHub gives; read more pages when a commit starts more jobs.
        $jobs = $client->get("https://api.github.com/repos/{$repoSlug}/commits/{$commitSha}/check-runs", ['per_page' => 100])->throw()->json('check_runs', []);

        foreach ((array) $jobs as $job) {
            if (preg_match('#/actions/runs/(\d+)#', (string) ($job['details_url'] ?? ''), $match) === 1) {
                $ids[(int) ($job['check_suite']['id'] ?? 0)] = (int) $match[1];
            }
        }

        return $ids;
    }

    /**
     * Whether anything CI-like exists for a commit: a workflow run (any status), a check run
     * other than Yak's own review check, or a commit status. Throws when GitHub cannot be
     * reached or refuses a request, so the caller can tell "nothing" apart from "could not find out".
     */
    public function commitHasCiActivity(int $installationId, string $repoSlug, string $commitSha): bool
    {
        $client = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId));

        $workflowRuns = $client->get("https://api.github.com/repos/{$repoSlug}/actions/runs", ['head_sha' => $commitSha, 'per_page' => 1])
            ->throw()->json('total_count', 0);

        if ((int) $workflowRuns > 0) {
            return true;
        }

        $checkRuns = $client->get("https://api.github.com/repos/{$repoSlug}/commits/{$commitSha}/check-runs", ['per_page' => 100])
            ->throw()->json('check_runs', []);

        // Yak's own check runs (review, config) are not CI.
        foreach ((array) $checkRuns as $run) {
            if (is_array($run) && ! $this->isOwnCheckRun($run)) {
                return true;
            }
        }

        return (int) $client->get("https://api.github.com/repos/{$repoSlug}/commits/{$commitSha}/status")
            ->throw()->json('total_count', 0) > 0;
    }

    /**
     * Whether the message of a commit tells GitHub to start no workflows, as Yak's snapshots of unfinished work do.
     * Throws when GitHub cannot be reached or refuses the request.
     */
    public function commitSkipsCi(int $installationId, string $repoSlug, string $commitSha): bool
    {
        $message = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
            ->get("https://api.github.com/repos/{$repoSlug}/commits/{$commitSha}")
            ->throw()->json('commit.message', '');

        return str_contains((string) $message, '[skip ci]');
    }

    /**
     * Whether anything other than GitHub Actions and Yak reports checks or statuses on a commit or branch.
     * Any non-2xx response throws.
     */
    public function hasOtherCi(int $installationId, string $repoSlug, string $ref): bool
    {
        $client = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId));
        $ref = self::encodeRef($ref);

        $checkRuns = (array) $client->get("https://api.github.com/repos/{$repoSlug}/commits/{$ref}/check-runs", ['per_page' => 100])
            ->throw()->json('check_runs', []);

        foreach ($checkRuns as $run) {
            if (is_array($run) && ($run['app']['slug'] ?? null) !== 'github-actions' && ! $this->isOwnCheckRun($run)) {
                return true;
            }
        }

        return (int) $client->get("https://api.github.com/repos/{$repoSlug}/commits/{$ref}/status")
            ->throw()->json('total_count', 0) > 0;
    }

    /**
     * Whether the newest commit pushed to a branch still has a workflow run
     * that has not finished (queued, waiting, requested, pending, or running).
     * Throws when GitHub cannot be reached or refuses the request.
     */
    public function hasUnfinishedWorkflowRunsForBranch(int $installationId, string $repoSlug, string $branch): bool
    {
        foreach ($this->latestCommitWorkflowRunsForBranch($installationId, $repoSlug, $branch) as $run) {
            if (self::isUnfinishedWorkflowRun($run)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{status: ?string}  $run
     */
    public static function isUnfinishedWorkflowRun(array $run): bool
    {
        return in_array($run['status'], ['queued', 'in_progress', 'waiting', 'requested', 'pending'], true);
    }

    /**
     * The commit SHA a branch currently points at, or null when the branch
     * cannot be read.
     */
    public function getBranchHeadSha(int $installationId, string $repoSlug, string $branch, bool $isTimeBounded = false): ?string
    {
        $response = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId), $isTimeBounded)
            ->get("https://api.github.com/repos/{$repoSlug}/branches/" . rawurlencode($branch));

        if (! $response->successful()) {
            return null;
        }

        $sha = $response->json('commit.sha');

        return is_string($sha) ? $sha : null;
    }

    /**
     * The head commit of a branch, or null only when GitHub says the branch does not exist. Any other answer, an error
     * or a timeout throws, so an outage never reads as "not pushed".
     */
    public function getBranchHeadShaOrFail(int $installationId, string $repoSlug, string $branch): ?string
    {
        $response = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
            ->get("https://api.github.com/repos/{$repoSlug}/branches/" . rawurlencode($branch));

        if ($response->status() === 404) {
            return null;
        }

        $sha = $response->successful() ? $response->json('commit.sha') : null;

        return is_string($sha) ? $sha : throw new \RuntimeException("GitHub returned {$response->status()} for the branch {$branch}.");
    }

    /**
     * Throws when GitHub does not answer, so an outage never reads as "not protected".
     */
    public function isBranchProtected(int $installationId, string $repoSlug, string $branch): bool
    {
        return $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
            ->get("https://api.github.com/repos/{$repoSlug}/branches/" . rawurlencode($branch))
            ->throw()
            ->json('protected') !== false;
    }

    /**
     * The commit SHA a branch points at, or null only when GitHub says the
     * branch does not exist. Any other failure throws, so a caller never
     * mistakes an outage or a missing permission for a missing branch.
     */
    public function findBranchHeadSha(int $installationId, string $repoSlug, string $branch, bool $isTimeBounded = false): ?string
    {
        $response = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId), $isTimeBounded)
            ->get("https://api.github.com/repos/{$repoSlug}/branches/" . rawurlencode($branch));

        if ($response->status() === 404) {
            return null;
        }

        $sha = $response->throw()->json('commit.sha');

        return is_string($sha) ? $sha : null;
    }

    /**
     * The raw contents of a file at a ref, or null when the file does not exist.
     *
     * Any other failure throws, so callers never mistake a GitHub outage or a
     * missing permission for a deleted file.
     *
     * The body is streamed and read up to MAX_BYTES + 1 bytes, so a huge file
     * is never held in memory. A file over the limit comes back as exactly
     * MAX_BYTES + 1 bytes, which the parser rejects with its "must be at most
     * 1 MiB" error.
     */
    public function getFileContents(int $installationId, string $repoSlug, string $path, string $ref): ?string
    {
        // A `..` would leave this repository: the HTTP client resolves it before it asks GitHub.
        if (array_intersect(['.', '..'], explode('/', $path)) !== []) {
            return null;
        }

        $encodedPath = implode('/', array_map('rawurlencode', explode('/', $path)));

        $response = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
            ->withHeaders(['Accept' => 'application/vnd.github.raw+json'])
            ->withOptions(['stream' => true])
            ->get("https://api.github.com/repos/{$repoSlug}/contents/{$encodedPath}", ['ref' => $ref]);

        if ($response->status() === 404 && $response->json('message') === 'Not Found') {
            return null;
        }

        if (! $response->successful()) {
            throw new \RuntimeException("GitHub returned {$response->status()} for {$path} at {$ref}.");
        }

        $limit = RepositoryConfigParser::MAX_BYTES + 1;

        if ((int) $response->header('Content-Length') > RepositoryConfigParser::MAX_BYTES) {
            return str_repeat('x', $limit);
        }

        $stream = $response->toPsrResponse()->getBody();
        $body = '';

        while (strlen($body) < $limit && ! $stream->eof()) {
            $body .= $stream->read($limit - strlen($body));
        }

        return $body;
    }

    /**
     * The first merged pull request that contains a commit.
     *
     * @return array{number: int, title: string, url: string, author: string|null, mergedAt: string}|null
     */
    public function findPullRequestForCommit(int $installationId, string $repoSlug, string $sha): ?array
    {
        $response = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
            ->get("https://api.github.com/repos/{$repoSlug}/commits/{$sha}/pulls");

        if (! $response->successful()) {
            return null;
        }

        foreach ((array) $response->json() as $pullRequest) {
            if (is_array($pullRequest) && ($pullRequest['merged_at'] ?? null) !== null) {
                return [
                    'number' => (int) $pullRequest['number'],
                    'title' => (string) $pullRequest['title'],
                    'url' => (string) $pullRequest['html_url'],
                    'author' => $pullRequest['user']['login'] ?? null,
                    'mergedAt' => (string) $pullRequest['merged_at'],
                ];
            }
        }

        return null;
    }

    /**
     * Commit files on top of a branch's head and point another branch at the
     * commit, creating the branch or force-moving it when it already exists.
     *
     * @param  array<string, string>  $files  repository path => file content
     */
    public function createBranchWithFiles(int $installationId, string $repoSlug, string $baseBranch, string $branch, array $files, string $message): string
    {
        $client = fn () => $this->installationClient(Repository::installationIdFor($repoSlug, $installationId));
        $base = $client()->get("https://api.github.com/repos/{$repoSlug}/branches/" . rawurlencode($baseBranch))->throw();

        $tree = [];
        foreach ($files as $path => $content) {
            $blob = $client()->post("https://api.github.com/repos/{$repoSlug}/git/blobs", ['content' => $content, 'encoding' => 'utf-8'])->throw();
            $tree[] = ['path' => $path, 'mode' => '100644', 'type' => 'blob', 'sha' => $blob->json('sha')];
        }

        $treeSha = $client()->post("https://api.github.com/repos/{$repoSlug}/git/trees", [
            'base_tree' => $base->json('commit.commit.tree.sha'), 'tree' => $tree,
        ])->throw()->json('sha');

        $commitSha = (string) $client()->post("https://api.github.com/repos/{$repoSlug}/git/commits", [
            'message' => $message, 'tree' => $treeSha, 'parents' => [$base->json('commit.sha')],
        ])->throw()->json('sha');

        $created = $client()->post("https://api.github.com/repos/{$repoSlug}/git/refs", ['ref' => "refs/heads/{$branch}", 'sha' => $commitSha]);

        if ($created->status() === 422 && str_contains((string) $created->json('message'), 'already exists')) {
            $client()->patch("https://api.github.com/repos/{$repoSlug}/git/refs/heads/{$branch}", ['sha' => $commitSha, 'force' => true])->throw();
        } else {
            $created->throw();
        }

        return $commitSha;
    }

    /**
     * The newest commit at or before a ref that changed a path, or null when
     * no commit did.
     *
     * @return array{sha: string, authorName: string, date: string, message: string}|null
     */
    public function latestCommitForPath(int $installationId, string $repoSlug, string $path, string $ref): ?array
    {
        $commit = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
            ->get("https://api.github.com/repos/{$repoSlug}/commits", ['path' => $path, 'sha' => $ref, 'per_page' => 1])
            ->throw()
            ->json('0');

        if (! is_array($commit)) {
            return null;
        }

        return [
            'sha' => (string) $commit['sha'],
            'authorName' => (string) ($commit['commit']['author']['name'] ?? ''),
            'date' => (string) ($commit['commit']['author']['date'] ?? ''),
            'message' => strtok((string) ($commit['commit']['message'] ?? ''), "\n") ?: '',
        ];
    }

    /**
     * Blob paths of a commit's full tree, or null when GitHub truncates the listing.
     *
     * @return list<string>|null
     */
    public function listTreePaths(int $installationId, string $repoSlug, string $sha): ?array
    {
        $blobs = $this->listTreeBlobs($installationId, $repoSlug, $sha);

        // A numeric file name comes back from an array key as an integer.
        return $blobs === null ? null : array_map(strval(...), array_keys($blobs));
    }

    /**
     * The git blob id of each file in a commit's full tree, by path, or null when GitHub truncates the listing.
     *
     * @return array<array-key, string>|null
     */
    public function listTreeBlobs(int $installationId, string $repoSlug, string $sha): ?array
    {
        $response = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
            ->get("https://api.github.com/repos/{$repoSlug}/git/trees/{$sha}", ['recursive' => 1])
            ->throw();

        if ($response->json('truncated') === true) {
            return null;
        }

        $blobs = [];
        foreach ((array) $response->json('tree') as $entry) {
            if (($entry['type'] ?? null) === 'blob') {
                $blobs[(string) $entry['path']] = (string) ($entry['sha'] ?? '');
            }
        }

        return $blobs;
    }

    /**
     * Create a check run. Returns null when the App lacks the Checks write permission.
     *
     * @param  array<string, mixed>  $checkRun  GitHub check-run payload
     */
    public function createCheckRun(int $installationId, string $repoSlug, array $checkRun): ?int
    {
        $response = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
            ->post("https://api.github.com/repos/{$repoSlug}/check-runs", $checkRun);

        if ($response->status() === 403) {
            Log::warning("GitHub refused the yak / config check on {$repoSlug} (403): the GitHub App may lack the Checks write permission, or the request was rate limited.");

            return null;
        }

        return (int) $response->throw()->json('id');
    }

    /**
     * Leaves Yak's own review check out of a list of check runs: it is not CI, so it must
     * never decide anything or show up beside the CI results. A run with that name from
     * another app stays in, and so does the `yak / config` check.
     *
     * @param  array<int, array<string, mixed>>  $runs
     * @return array<int, array<string, mixed>>
     */
    private function withoutReviewCheck(array $runs): array
    {
        return array_values(array_filter($runs, fn (array $run): bool => ! $this->isReviewCheck($run)));
    }

    /**
     * @param  array<string, mixed>  $run
     */
    private function isReviewCheck(array $run): bool
    {
        if (! ReviewWording::isCheckName($run['name'] ?? null)) {
            return false;
        }

        return ! is_array($run['app'] ?? null) || $this->isOwnCheckRun($run);
    }

    /**
     * Whether Yak's own GitHub app posted the check run.
     *
     * @param  array<string, mixed>  $run
     */
    private function isOwnCheckRun(array $run): bool
    {
        $app = $run['app'] ?? null;
        if (! is_array($app)) {
            return false;
        }

        $appId = (string) config('yak.channels.github.app_id');
        if ($appId !== '' && (string) ($app['id'] ?? '') === $appId) {
            return true;
        }

        return isset($app['slug']) && $this->appBotLogin() === $app['slug'] . '[bot]';
    }

    /**
     * Patches a check run. Best effort: a refusal or a lost connection is logged and answered with false.
     *
     * @param  array<string, mixed>  $checkRun  the fields to change
     */
    public function updateCheckRun(int $installationId, string $repoSlug, int $checkRunId, array $checkRun): bool
    {
        try {
            $response = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
                ->patch("https://api.github.com/repos/{$repoSlug}/check-runs/{$checkRunId}", $checkRun);
        } catch (\Throwable $exception) {
            Log::warning("Could not update check run {$checkRunId} on {$repoSlug}: {$exception->getMessage()}");

            return false;
        }

        if (! $response->successful()) {
            Log::warning("GitHub refused to update check run {$checkRunId} on {$repoSlug} ({$response->status()}).");
        }

        return $response->successful();
    }

    /**
     * Re-run only the failed jobs of a workflow run, as a new attempt of the same run.
     *
     * @param  bool  $isTimeBounded  fail fast (2 s connect, 3 s total), for callers that answer a waiting user
     */
    public function rerunFailedJobs(int $installationId, string $repoSlug, int $runId, bool $isTimeBounded = false): bool
    {
        return $this->rerunFailedJobsResponse($installationId, $repoSlug, $runId, $isTimeBounded)->successful();
    }

    /**
     * The raw answer to a rerun of the failed jobs, for callers that tell a refusal GitHub keeps giving apart from a passing failure.
     * GitHub refuses the `[]` body an empty array encodes to, so the request sends an empty JSON object.
     */
    public function rerunFailedJobsResponse(int $installationId, string $repoSlug, int $runId, bool $isTimeBounded = false): Response
    {
        return $this->installationClient(Repository::installationIdFor($repoSlug, $installationId), $isTimeBounded)
            ->withBody('{}', 'application/json')
            ->post("https://api.github.com/repos/{$repoSlug}/actions/runs/{$runId}/rerun-failed-jobs");
    }

    /**
     * A client error other than a timeout or a rate limit (a run older than a month, a disabled workflow, a missing permission) is given again on every repeat.
     */
    public static function isLastingRefusal(Response $response): bool
    {
        if (in_array($response->status(), [408, 429], true)) {
            return false;
        }

        $isSecondaryRateLimit = $response->status() === 403
            && ($response->header('retry-after') !== '' || $response->header('x-ratelimit-remaining') === '0');

        return $response->clientError() && ! $isSecondaryRateLimit;
    }

    /**
     * @return array<int, string>
     */
    public function getChangedFiles(int $installationId, string $repoSlug, int $prNumber): array
    {
        $token = $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId));

        $response = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->get("https://api.github.com/repos/{$repoSlug}/pulls/{$prNumber}/files");

        /** @var array<int, array{filename: string}> $files */
        $files = $response->json();

        return array_map(fn (array $file): string => $file['filename'], $files);
    }

    /**
     * Compare two branches via the GitHub Compare API.
     *
     * Returns the list of changed file paths and the total LOC delta
     * (additions + deletions). Used by the post-CI jobs that need this
     * data without a local checkout.
     *
     * @return array{files: array<int, string>, loc_changed: int}
     */
    public function compareBranches(int $installationId, string $repoSlug, string $base, string $head): array
    {
        $token = $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId));

        $response = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->get("https://api.github.com/repos/{$repoSlug}/compare/{$base}...{$head}");

        /** @var array{files?: array<int, array{filename: string, additions?: int|null, deletions?: int|null}>} $data */
        $data = $response->json();
        $files = $data['files'] ?? [];

        $loc = 0;
        $names = [];
        foreach ($files as $file) {
            $loc += ($file['additions'] ?? 0) + ($file['deletions'] ?? 0);
            $names[] = $file['filename'];
        }

        return ['files' => $names, 'loc_changed' => $loc];
    }

    /**
     * The messages of the commits the head branch adds to the base, oldest first, or an empty list
     * when GitHub cannot say. GitHub returns at most 250 commits.
     *
     * @return list<string>
     */
    public function branchCommitMessages(int $installationId, string $repoSlug, string $base, string $head): array
    {
        $response = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
            ->get('https://api.github.com/repos/' . $repoSlug . '/compare/' . self::encodeRef($base) . '...' . self::encodeRef($head));

        if (! $response->successful()) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn (mixed $commit): string => is_array($commit) ? trim((string) ($commit['commit']['message'] ?? '')) : '',
            (array) ($response->json('commits') ?? []),
        )));
    }

    /**
     * How many commits the head branch is behind the base branch. Throws when GitHub cannot say.
     */
    public function commitsBehind(int $installationId, string $repoSlug, string $base, string $head, bool $isTimeBounded = false): int
    {
        return (int) $this->installationClient(Repository::installationIdFor($repoSlug, $installationId), $isTimeBounded)
            ->get("https://api.github.com/repos/{$repoSlug}/compare/" . rawurlencode($base) . '...' . rawurlencode($head))
            ->throw()->json('behind_by', 0);
    }

    /**
     * Merges the pull request's base branch into its head branch. GitHub answers 202 when it
     * queued the merge and 422 when the merge conflicts.
     */
    public function updatePullRequestBranchResponse(int $installationId, string $repoSlug, int $prNumber): Response
    {
        return $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
            ->put("https://api.github.com/repos/{$repoSlug}/pulls/{$prNumber}/update-branch");
    }

    /**
     * Merges `$head` into `$base` without a pull request. GitHub answers 201 for a new merge
     * commit, 204 when `$base` already has everything, and 409 when the merge conflicts.
     */
    public function mergeBranchResponse(int $installationId, string $repoSlug, string $base, string $head): Response
    {
        return $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
            ->post("https://api.github.com/repos/{$repoSlug}/merges", ['base' => $base, 'head' => $head]);
    }

    /**
     * Whether every check run on a commit has completed. Throws on API
     * failure so an outage is not read as finished checks.
     */
    public function allCheckRunsCompleted(int $installationId, string $repoSlug, string $sha): bool
    {
        $checks = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
            ->get("https://api.github.com/repos/{$repoSlug}/commits/{$sha}/check-runs", ['per_page' => 100, 'filter' => 'latest'])
            ->throw()->json();

        foreach ($this->withoutReviewCheck((array) ($checks['check_runs'] ?? [])) as $run) {
            if (($run['status'] ?? null) !== 'completed') {
                return false;
            }
        }

        return true;
    }

    /**
     * Bounded evidence reads: large or incomplete responses prevent approval.
     *
     * @return array<string, mixed>
     */
    public function approvalEvidence(int $installationId, string $repoSlug, int $prNumber, string $sha, string $baseRef): array
    {
        $client = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))->timeout(20);
        $checks = $client->get("https://api.github.com/repos/{$repoSlug}/commits/{$sha}/check-runs", [
            'per_page' => 100, 'filter' => 'latest',
        ])->throw()->json();
        $statuses = $client->get("https://api.github.com/repos/{$repoSlug}/commits/{$sha}/status", [
            'per_page' => 100,
        ])->throw()->json();

        [$owner, $name] = explode('/', $repoSlug, 2);
        $query = <<<'GRAPHQL'
query($owner: String!, $name: String!, $number: Int!) {
  repository(owner: $owner, name: $name) {
    pullRequest(number: $number) {
      reviewThreads(first: 100) {
        nodes { isResolved }
        pageInfo { hasNextPage }
      }
    }
  }
}
GRAPHQL;
        $threads = $client->post('https://api.github.com/graphql', [
            'query' => $query,
            'variables' => ['owner' => $owner, 'name' => $name, 'number' => $prNumber],
        ])->throw()->json();
        $connection = data_get($threads, 'data.repository.pullRequest.reviewThreads');
        $clear = empty($threads['errors']) && is_array($connection)
            && ($connection['pageInfo']['hasNextPage'] ?? true) === false
            && isset($connection['nodes']) && is_array($connection['nodes']);
        foreach (($connection['nodes'] ?? []) as $thread) {
            $clear = $clear && ($thread['isResolved'] ?? false) === true;
        }

        return [
            'check_runs' => $this->withoutReviewCheck((array) ($checks['check_runs'] ?? [])),
            'total_count' => $checks['total_count'] ?? -1,
            'statuses' => $statuses['statuses'] ?? [],
            'status_count' => $statuses['total_count'] ?? -1,
            'threads_clear' => $clear,
        ];
    }

    /**
     * The App's webhook deliveries since a moment that GitHub counts as failed, newest first. Each attempt is its own
     * entry; attempts of one event share the `guid`. Throws when GitHub does not answer.
     *
     * @return list<array{id: int, guid: string, status: string, status_code: int, event: string, action: ?string, repository_id: ?int}>
     */
    public function failedWebhookDeliveries(\DateTimeInterface $since): array
    {
        $deliveries = [];
        $cursor = null;

        do {
            $response = $this->appClient()
                ->get('https://api.github.com/app/hook/deliveries', array_filter(['status' => 'failure', 'per_page' => 100, 'cursor' => $cursor]))
                ->throw();

            foreach ((array) $response->json() as $delivery) {
                if (CarbonImmutable::parse($delivery['delivered_at'])->lt($since)) {
                    return $deliveries;
                }

                $deliveries[] = [
                    'id' => (int) $delivery['id'],
                    'guid' => (string) $delivery['guid'],
                    'status' => (string) $delivery['status'],
                    'status_code' => (int) $delivery['status_code'],
                    'event' => (string) $delivery['event'],
                    'action' => $delivery['action'] ?? null,
                    'repository_id' => $delivery['repository_id'] ?? null,
                ];
            }

            $cursor = preg_match('/[?&]cursor=([^&>]+)[^>]*>; rel="next"/', $response->header('Link'), $match) === 1 ? urldecode($match[1]) : null;
        } while ($cursor !== null);

        return $deliveries;
    }

    /** Asks GitHub to send one webhook delivery again. Throws when GitHub refuses. */
    public function resendWebhookDelivery(int $deliveryId): void
    {
        $this->appClient()
            // GitHub rejects the empty list that a POST without data sends.
            ->withBody('{}', 'application/json')
            ->post("https://api.github.com/app/hook/deliveries/{$deliveryId}/attempts")
            ->throw();
    }

    /** A client that signs in as the App itself, for the endpoints that take no installation token. */
    private function appClient(): PendingRequest
    {
        return Http::withToken($this->generateJwt())
            ->connectTimeout(5)
            ->timeout(10)
            ->withHeaders(['Accept' => 'application/vnd.github+json']);
    }

    public function generateJwt(): string
    {
        $appId = (string) config('yak.channels.github.app_id');
        $privateKey = (string) config('yak.channels.github.private_key');

        $now = time();
        $header = $this->base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $payload = $this->base64UrlEncode(json_encode([
            'iat' => $now - 60,
            'exp' => $now + (10 * 60),
            'iss' => $appId,
        ], JSON_THROW_ON_ERROR));

        $dataToSign = "{$header}.{$payload}";
        openssl_sign($dataToSign, $signature, $privateKey, OPENSSL_ALGO_SHA256);

        return "{$header}.{$payload}.{$this->base64UrlEncode($signature)}";
    }

    /**
     * List the files changed in a PR, including each file's patch. Used
     * to filter review findings down to lines that actually live inside a
     * diff hunk — GitHub rejects the whole review otherwise.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listPullRequestFiles(int $installationId, string $repoSlug, int $prNumber): array
    {
        $token = $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId));
        $results = [];
        $page = 1;

        while (true) {
            $response = Http::withToken($token)
                ->withHeaders(['Accept' => 'application/vnd.github+json'])
                ->get("https://api.github.com/repos/{$repoSlug}/pulls/{$prNumber}/files", [
                    'per_page' => 100,
                    'page' => $page,
                ]);

            $batch = $response->json();
            if (! is_array($batch) || ! array_is_list($batch) || $batch === []) {
                break;
            }

            $results = array_merge($results, $batch);

            if (count($batch) < 100) {
                break;
            }

            $page++;
        }

        return $results;
    }

    /**
     * Like listPullRequestFiles, but any non-2xx response, on any page, throws.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listPullRequestFilesOrFail(int $installationId, string $repoSlug, int $prNumber): array
    {
        $token = $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId));
        $results = [];

        for ($page = 1; ; $page++) {
            $batch = Http::withToken($token)
                ->withHeaders(['Accept' => 'application/vnd.github+json'])
                ->get("https://api.github.com/repos/{$repoSlug}/pulls/{$prNumber}/files", ['per_page' => 100, 'page' => $page])
                ->throw()
                ->json();

            if (! is_array($batch) || ! array_is_list($batch) || $batch === []) {
                break;
            }

            $results = array_merge($results, $batch);

            if (count($batch) < 100) {
                break;
            }
        }

        return $results;
    }

    /**
     * Posts a review. Any failure except a rejection is tried again twice, because GitHub may only be down for a moment.
     *
     * @param  array<int, array{path: string, line: int, body: string, start_line?: int, start_side?: string}>  $comments
     * @return array<string, mixed>
     *
     * @throws PullRequestReviewRejected when GitHub refuses the content of the review
     */
    public function createPullRequestReview(
        int $installationId,
        string $repoSlug,
        int $prNumber,
        string $body,
        string $event,
        array $comments,
        ?string $commitSha = null,
    ): array {
        $startedAt = CarbonImmutable::now();

        return retry([5_000, 20_000], function (int $attempt) use ($installationId, $repoSlug, $prNumber, $body, $event, $comments, $commitSha, $startedAt): array {
            // GitHub can save a review and still answer with an error, so a second post could double it.
            $saved = $attempt === 1 ? null : $this->savedPullRequestReview($installationId, $repoSlug, $prNumber, $body, $commitSha, $startedAt);

            if ($saved !== null) {
                return $saved;
            }

            $token = $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId));

            $response = Http::withToken($token)
                ->withHeaders(['Accept' => 'application/vnd.github+json'])
                ->post("https://api.github.com/repos/{$repoSlug}/pulls/{$prNumber}/reviews", array_filter([
                    'body' => $body,
                    'event' => $event,
                    'comments' => $comments,
                    'commit_id' => $commitSha,
                ], fn (mixed $value): bool => $value !== null));

            if ($response->status() === 422) {
                throw new PullRequestReviewRejected("GitHub rejected pull_request review (status 422): {$response->body()}");
            }

            if (! $response->successful()) {
                throw new \RuntimeException("GitHub did not take the pull_request review (status {$response->status()}): {$response->body()}");
            }

            /** @var array<string, mixed> */
            return $response->json();
        }, when: fn (\Throwable $exception): bool => ! $exception instanceof PullRequestReviewRejected);
    }

    /**
     * The review with this text on this commit that GitHub saved since the given moment.
     *
     * @return array<string, mixed>|null
     */
    private function savedPullRequestReview(int $installationId, string $repoSlug, int $prNumber, string $body, ?string $commitSha, CarbonImmutable $since): ?array
    {
        $normalize = fn (string $text): string => trim(str_replace("\r\n", "\n", $text));

        return array_find(
            $this->listPullRequestReviews($installationId, $repoSlug, $prNumber),
            fn (array $review): bool => $normalize((string) ($review['body'] ?? '')) === $normalize($body)
                && ($commitSha === null || ($review['commit_id'] ?? null) === $commitSha)
                // A minute of room for a clock that differs from GitHub's.
                && CarbonImmutable::parse((string) ($review['submitted_at'] ?? '1970-01-01'))->gte($since->subMinute()),
        );
    }

    /**
     * List the inline comments attached to a submitted PR review, in
     * creation order. The create-review response does not include them,
     * so they have to be fetched separately after posting.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listReviewComments(int $installationId, string $repoSlug, int $prNumber, int $reviewId): array
    {
        $token = $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId));
        $results = [];
        $page = 1;

        while (true) {
            $response = Http::withToken($token)
                ->withHeaders(['Accept' => 'application/vnd.github+json'])
                ->get("https://api.github.com/repos/{$repoSlug}/pulls/{$prNumber}/reviews/{$reviewId}/comments", [
                    'per_page' => 100,
                    'page' => $page,
                ]);

            $batch = $response->json();
            if (! is_array($batch) || ! array_is_list($batch) || $batch === []) {
                break;
            }

            $results = array_merge($results, $batch);

            if (count($batch) < 100) {
                break;
            }

            $page++;
        }

        return $results;
    }

    /**
     * The parent of a threaded reply, so a terse summon like "fix this" reaches
     * the agent together with the comment it answers.
     *
     * @return array{author: string, body: string}|null
     */
    public function getReviewComment(int $installationId, string $repoSlug, int $commentId): ?array
    {
        $response = Http::withToken($this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId)))
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->get("https://api.github.com/repos/{$repoSlug}/pulls/comments/{$commentId}");

        if (! $response->successful() || ! is_string($response->json('body'))) {
            return null;
        }

        return [
            'author' => (string) $response->json('user.login', ''),
            'body' => (string) $response->json('body'),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listOpenPullRequests(int $installationId, string $repoSlug, bool $orFail = false): array
    {
        $token = $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId));
        $results = [];
        $page = 1;

        while (true) {
            $response = Http::withToken($token)
                ->withHeaders(['Accept' => 'application/vnd.github+json'])
                ->get("https://api.github.com/repos/{$repoSlug}/pulls", [
                    'state' => 'open',
                    'per_page' => 100,
                    'page' => $page,
                ]);

            if ($orFail) {
                $response->throw();
            }

            $batch = $response->json();
            if (! is_array($batch) || ! array_is_list($batch) || $batch === []) {
                break;
            }

            $results = array_merge($results, $batch);

            if (count($batch) < 100) {
                break;
            }

            $page++;
        }

        return $results;
    }

    /**
     * Pull requests merged within the last `$withinHours`, most recently
     * updated first.
     *
     * The CI scan looks back further than it runs, so a fix that merged an
     * hour ago still leaves pre-fix failures inside the window. Without the
     * merged PRs, those failures look like an unfixed flaky test.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listRecentlyMergedPullRequests(int $installationId, string $repoSlug, int $withinHours, int $limit = 50): array
    {
        $token = $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId));
        $cutoff = now()->subHours($withinHours);
        $results = [];
        $page = 1;

        while (count($results) < $limit) {
            $response = Http::withToken($token)
                ->withHeaders(['Accept' => 'application/vnd.github+json'])
                ->get("https://api.github.com/repos/{$repoSlug}/pulls", [
                    'state' => 'closed',
                    'sort' => 'updated',
                    'direction' => 'desc',
                    'per_page' => 100,
                    'page' => $page,
                ]);

            $batch = $response->json();
            if (! is_array($batch) || ! array_is_list($batch) || $batch === []) {
                break;
            }

            $stale = false;

            foreach ($batch as $pr) {
                if (! is_array($pr)) {
                    continue;
                }

                $updatedAt = isset($pr['updated_at']) && is_string($pr['updated_at'])
                    ? CarbonImmutable::parse($pr['updated_at'])
                    : null;

                // Sorted by updated_at desc, so once we are past the cutoff
                // every remaining page is older too.
                if ($updatedAt !== null && $updatedAt->lt($cutoff)) {
                    $stale = true;
                    break;
                }

                $mergedAt = isset($pr['merged_at']) && is_string($pr['merged_at'])
                    ? CarbonImmutable::parse($pr['merged_at'])
                    : null;

                if ($mergedAt !== null && $mergedAt->gte($cutoff)) {
                    $results[] = $pr;
                }
            }

            if ($stale || count($batch) < 100) {
                break;
            }

            $page++;
        }

        return array_slice($results, 0, $limit);
    }

    /**
     * @return array<string, mixed>
     */
    public function getPullRequest(int $installationId, string $repoSlug, int $prNumber, bool $isTimeBounded = false): array
    {
        $token = $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId), $isTimeBounded);

        $response = Http::withToken($token)
            ->when($isTimeBounded, fn (PendingRequest $request) => $request->connectTimeout(2)->timeout(3))
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->get("https://api.github.com/repos/{$repoSlug}/pulls/{$prNumber}");

        $json = $response->json();

        return is_array($json) ? $json : [];
    }

    /**
     * One pull request, or null when it does not exist. Any other failure
     * throws, so an outage is not mistaken for a missing PR.
     *
     * @return array<string, mixed>|null
     */
    public function getPullRequestOrFail(int $installationId, string $repoSlug, int $prNumber, bool $isTimeBounded = false): ?array
    {
        $response = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId), $isTimeBounded)
            ->get("https://api.github.com/repos/{$repoSlug}/pulls/{$prNumber}");

        if ($response->status() === 404) {
            return null;
        }

        return (array) $response->throw()->json();
    }

    /**
     * The unified diff between two commits, measured from their merge base like
     * a pull request's diff. Null when GitHub cannot serve it (too large, gone).
     */
    public function getCompareDiff(int $installationId, string $repoSlug, string $baseSha, string $headSha): ?string
    {
        $response = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
            ->withHeaders(['Accept' => 'application/vnd.github.diff'])
            ->get("https://api.github.com/repos/{$repoSlug}/compare/{$baseSha}...{$headSha}");

        return $response->successful() ? $response->body() : null;
    }

    /**
     * One workflow run. Any non-2xx response throws.
     *
     * @return array{path: string, name: string, event: string, head_repository_full_name: ?string, head_branch: ?string, head_sha: string}
     */
    public function getWorkflowRun(int $installationId, string $repoSlug, int $runId): array
    {
        $run = (array) $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
            ->get("https://api.github.com/repos/{$repoSlug}/actions/runs/{$runId}")
            ->throw()
            ->json();

        return [
            'path' => (string) ($run['path'] ?? ''),
            'name' => (string) ($run['name'] ?? ''),
            'event' => (string) ($run['event'] ?? ''),
            'head_repository_full_name' => $run['head_repository']['full_name'] ?? null,
            'head_branch' => $run['head_branch'] ?? null,
            'head_sha' => (string) ($run['head_sha'] ?? ''),
        ];
    }

    /**
     * Whether `$name` is a tag of the repository. A tag run reports the tag
     * name as its head branch. Any failed lookup counts as not a tag.
     */
    public function isTag(int $installationId, string $repoSlug, string $name): bool
    {
        return $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
            ->get("https://api.github.com/repos/{$repoSlug}/git/ref/tags/" . self::encodeRef($name))
            ->successful();
    }

    /**
     * How `$head` relates to `$base` (`ahead`, `behind`, `identical` or
     * `diverged`) and their merge base. Any non-2xx response throws.
     *
     * @return array{status: string, merge_base_sha: string}
     */
    public function compareCommits(int $installationId, string $repoSlug, string $base, string $head): array
    {
        $comparison = (array) $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
            ->get('https://api.github.com/repos/' . $repoSlug . '/compare/' . self::encodeRef($base) . '...' . self::encodeRef($head))
            ->throw()
            ->json();

        return [
            'status' => (string) ($comparison['status'] ?? ''),
            'merge_base_sha' => (string) ($comparison['merge_base_commit']['sha'] ?? ''),
        ];
    }

    /**
     * The commits and changed files between two commits, for a view that shows what was pushed since a review. With
     * 100 commits a page, GitHub returns the first 100 commits and up to 300 files; a file too large for GitHub has no patch.
     * Any non-2xx response throws.
     *
     * @return array{commits: list<array{sha: string, message: string, author: string, at: ?string}>, files: list<array{path: string, oldPath: ?string, status: string, additions: int, deletions: int, patch: ?string}>, isTruncated: bool}
     */
    public function compareForReview(int $installationId, string $repoSlug, string $base, string $head): array
    {
        $comparison = (array) $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
            ->get('https://api.github.com/repos/' . $repoSlug . '/compare/' . self::encodeRef($base) . '...' . self::encodeRef($head), ['per_page' => 100])
            ->throw()
            ->json();
        $files = array_values(array_filter((array) ($comparison['files'] ?? []), is_array(...)));

        return [
            'commits' => array_values(array_map(fn (array $commit): array => [
                'sha' => (string) ($commit['sha'] ?? ''),
                'message' => (string) strtok((string) ($commit['commit']['message'] ?? ''), "\n"),
                'author' => (string) ($commit['author']['login'] ?? $commit['commit']['author']['name'] ?? ''),
                'at' => $commit['commit']['author']['date'] ?? null,
            ], array_filter((array) ($comparison['commits'] ?? []), is_array(...)))),
            'files' => array_map(fn (array $file): array => [
                'path' => (string) ($file['filename'] ?? ''),
                'oldPath' => isset($file['previous_filename']) ? (string) $file['previous_filename'] : null,
                'status' => (string) ($file['status'] ?? 'modified'),
                'additions' => (int) ($file['additions'] ?? 0),
                'deletions' => (int) ($file['deletions'] ?? 0),
                'patch' => isset($file['patch']) ? (string) $file['patch'] : null,
            ], $files),
            'isTruncated' => count($files) >= self::MAX_COMPARED_FILES || (int) ($comparison['ahead_by'] ?? 0) > count((array) ($comparison['commits'] ?? [])),
        ];
    }

    /**
     * Whether `$ancestorSha` is reachable from `$descendantSha`. A commit's
     * ancestry never changes, so the answer is cached.
     */
    public function isAncestor(int $installationId, string $repoSlug, string $ancestorSha, string $descendantSha): bool
    {
        return Cache::remember(
            "github-ancestor:{$repoSlug}:{$ancestorSha}:{$descendantSha}",
            now()->addDay(),
            fn (): bool => in_array(
                $this->compareCommits($installationId, $repoSlug, $ancestorSha, $descendantSha)['status'],
                ['ahead', 'identical'],
                true,
            ),
        );
    }

    /**
     * The parents of a commit, the branch that was merged into first. Any non-2xx response throws.
     *
     * @return list<string>
     */
    public function commitParents(int $installationId, string $repoSlug, string $sha): array
    {
        $parents = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
            ->get('https://api.github.com/repos/' . $repoSlug . '/git/commits/' . rawurlencode($sha))
            ->throw()
            ->json('parents');

        return array_values(array_map(fn (array $parent): string => (string) $parent['sha'], (array) $parents));
    }

    /**
     * The files a branch changes against a base, or null when either ref does
     * not exist. GitHub returns at most 300 files.
     *
     * @return list<array{filename: string, previous_filename?: string}>|null
     */
    public function compareFilesOrFail(int $installationId, string $repoSlug, string $base, string $head): ?array
    {
        $response = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
            ->get('https://api.github.com/repos/' . $repoSlug . '/compare/' . self::encodeRef($base) . '...' . self::encodeRef($head));

        if ($response->status() === 404) {
            return null;
        }

        return array_values((array) $response->throw()->json('files'));
    }

    /**
     * The collaborator's `role_name` on a repository. Null when GitHub has no
     * such collaborator (404). Any other failure throws.
     */
    public function collaboratorRole(int $installationId, string $repoSlug, string $login): ?string
    {
        $permission = $this->collaboratorPermission($installationId, $repoSlug, $login);

        return $permission === null ? null : (string) ($permission['role_name'] ?? '');
    }

    /**
     * The collaborator permission payload (`role_name`, `user.permissions`),
     * or null on 404. Any other failure throws.
     *
     * @return array<string, mixed>|null
     */
    public function collaboratorPermission(int $installationId, string $repoSlug, string $login, bool $isTimeBounded = false): ?array
    {
        $response = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId), $isTimeBounded)
            ->get('https://api.github.com/repos/' . $repoSlug . '/collaborators/' . rawurlencode($login) . '/permission');

        if ($response->status() === 404) {
            return null;
        }

        return (array) $response->throw()->json();
    }

    /**
     * Everyone who can open the repository: its collaborators, the members of its teams, and the members and owners of the
     * organization it is open to.
     *
     * @return array<int, RepositoryPermission> by GitHub user id
     */
    public function repositoryCollaborators(int $installationId, string $repoSlug): array
    {
        $people = [];
        $page = 1;

        do {
            $answer = (array) $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
                ->timeout(20)
                ->get("https://api.github.com/repos/{$repoSlug}/collaborators", ['affiliation' => 'all', 'per_page' => 100, 'page' => $page++])
                ->throw()
                ->json();

            foreach ($answer as $person) {
                $permission = RepositoryPermission::fromGitHub((array) ($person['permissions'] ?? []));

                if ($permission !== null && (int) ($person['id'] ?? 0) > 0) {
                    $people[(int) $person['id']] = $permission;
                }
            }
        } while (count($answer) === 100);

        return $people;
    }

    /** The current login for a GitHub user id, or null when the account is gone. */
    public function loginForUserId(int $installationId, int $githubId, bool $isTimeBounded = false): ?string
    {
        $response = $this->installationClient($installationId, $isTimeBounded)->get('https://api.github.com/user/' . $githubId);

        if ($response->status() === 404) {
            return null;
        }

        $login = $response->throw()->json('login');

        return is_string($login) && $login !== '' ? $login : null;
    }

    /** Delete a branch. A branch that is already gone counts as deleted. */
    public function deleteBranch(int $installationId, string $repoSlug, string $branch): bool
    {
        $encodedBranch = implode('/', array_map('rawurlencode', explode('/', $branch)));

        $response = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
            ->delete('https://api.github.com/repos/' . $repoSlug . '/git/refs/heads/' . $encodedBranch);

        if ($response->status() === 422 && str_contains((string) $response->json('message'), 'Reference does not exist')) {
            return true;
        }

        return $response->throw()->status() === 204;
    }

    /**
     * Whether the branch requires status checks, read from the branch itself
     * (its `protection` summary, which the app can read without the
     * Administration permission) or from a ruleset. A 404 on the branch means
     * no checks; any other failure throws.
     */
    public function hasRequiredStatusChecks(int $installationId, string $repoSlug, string $branch): bool
    {
        return $this->requiredStatusChecks($installationId, $repoSlug, $branch)['present'];
    }

    /**
     * The same read as {@see hasRequiredStatusChecks()}, with the names of the required checks when GitHub
     * lists them.
     *
     * @return array{present: bool, names: list<string>}
     */
    public function requiredStatusChecks(int $installationId, string $repoSlug, string $branch): array
    {
        $client = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))->timeout(20);
        $encodedBranch = self::encodeRef($branch);

        $branchResponse = $client->get("https://api.github.com/repos/{$repoSlug}/branches/{$encodedBranch}");

        if ($branchResponse->status() === 404) {
            return ['present' => false, 'names' => []];
        }

        $protection = (array) $branchResponse->throw()->json('protection');
        $required = (array) ($protection['required_status_checks'] ?? []);

        if (($protection['enabled'] ?? false) === true
            && ($required['enforcement_level'] ?? null) !== 'off'
            && (! empty($required['checks'] ?? []) || ! empty($required['contexts'] ?? []))) {
            return ['present' => true, 'names' => self::checkNames((array) ($required['checks'] ?? []), (array) ($required['contexts'] ?? []))];
        }

        $rules = $client->get("https://api.github.com/repos/{$repoSlug}/rules/branches/{$encodedBranch}")->throw()->json();

        foreach ((array) $rules as $rule) {
            if (($rule['type'] ?? null) === 'required_status_checks' && ! empty($rule['parameters']['required_status_checks'] ?? [])) {
                return ['present' => true, 'names' => self::checkNames((array) $rule['parameters']['required_status_checks'], [])];
            }
        }

        return ['present' => false, 'names' => []];
    }

    /**
     * @param  array<int, mixed>  $checks  Entries with a `context`, or plain names
     * @param  array<int, mixed>  $contexts
     * @return list<string>
     */
    private static function checkNames(array $checks, array $contexts): array
    {
        $names = [];

        foreach ([...$checks, ...$contexts] as $check) {
            $name = is_array($check) ? ($check['context'] ?? null) : $check;

            if (is_string($name) && $name !== '') {
                $names[$name] = $name;
            }
        }

        return array_values($names);
    }

    /** A ref for a URL path: every segment is percent-encoded and the slashes are too. */
    public static function encodeRef(string $ref): string
    {
        return implode('%2F', array_map('rawurlencode', explode('/', $ref)));
    }

    /**
     * Every commit on a PR, oldest first. Throws on a GitHub error. Used to count commits that
     * someone other than Yak pushed to a Yak branch before it merged.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listPullRequestCommits(int $installationId, string $repoSlug, int $prNumber): array
    {
        $results = [];
        $page = 1;

        while (true) {
            $response = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
                ->get("https://api.github.com/repos/{$repoSlug}/pulls/{$prNumber}/commits", [
                    'per_page' => 100,
                    'page' => $page,
                ])
                ->throw();

            $batch = $response->json();
            if (! is_array($batch) || ! array_is_list($batch) || $batch === []) {
                break;
            }

            $results = array_merge($results, $batch);

            if (count($batch) < 100) {
                break;
            }

            $page++;
        }

        return $results;
    }

    /**
     * Submitted reviews on a PR, oldest first. Throws on failure, so an outage
     * is not mistaken for a PR nobody reviewed.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listPullRequestReviews(int $installationId, string $repoSlug, int $prNumber): array
    {
        // ponytail: first 100 reviews only; paginate if a PR ever collects more.
        $reviews = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
            ->get("https://api.github.com/repos/{$repoSlug}/pulls/{$prNumber}/reviews", ['per_page' => 100])
            ->throw()
            ->json();

        return is_array($reviews) ? $reviews : [];
    }

    /**
     * The comments on a pull request itself, without the ones in its review threads. The oldest come first.
     *
     * @return list<array<string, mixed>>
     */
    public function listPullRequestComments(int $installationId, string $repoSlug, int $prNumber): array
    {
        $comments = [];

        for ($page = 1; $page <= 10; $page++) {
            $answer = (array) $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
                ->get("https://api.github.com/repos/{$repoSlug}/issues/{$prNumber}/comments", ['per_page' => 100, 'page' => $page])
                ->throw()
                ->json();
            array_push($comments, ...array_values($answer));

            if (count($answer) < 100) {
                return $comments;
            }
        }

        throw new \RuntimeException("{$repoSlug}#{$prNumber} has more comments than Yak stores");
    }

    /**
     * Patch an existing PR. Typically used to edit the body (e.g. to append
     * a walkthrough video link once the render completes asynchronously).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function updatePullRequest(int $installationId, string $repoSlug, int $prNumber, array $data): array
    {
        $token = $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId));

        $response = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->patch("https://api.github.com/repos/{$repoSlug}/pulls/{$prNumber}", $data);

        if (! $response->successful()) {
            throw new \RuntimeException(sprintf(
                'GitHub rejected pull_request PATCH (status %d): %s',
                $response->status(),
                (string) $response->body(),
            ));
        }

        /** @var array<string, mixed> */
        return $response->json();
    }

    /**
     * Every reaction on a review comment. Throws on failure, so an outage is
     * not mistaken for a comment without reactions.
     *
     * @return list<array<string, mixed>>
     */
    public function listCommentReactions(int $installationId, string $repoSlug, int $commentId): array
    {
        $reactions = [];
        $page = 1;

        do {
            $answer = (array) $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
                ->get("https://api.github.com/repos/{$repoSlug}/pulls/comments/{$commentId}/reactions", ['per_page' => 100, 'page' => $page++])
                ->throw()
                ->json();
            array_push($reactions, ...array_values($answer));
        } while (count($answer) === 100);

        return $reactions;
    }

    /**
     * Fetch the PR's review threads with their resolution status and the
     * GitHub database ids of each comment in the thread. Used to filter
     * prior findings down to those whose threads the PR author hasn't
     * already resolved.
     *
     * @return array<int, array{thread_id: string, is_resolved: bool, comment_database_ids: array<int, int>}>
     */
    public function listReviewThreads(int $installationId, string $repoSlug, int $prNumber): array
    {
        $token = $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId));

        [$owner, $name] = explode('/', $repoSlug, 2);

        $query = <<<'GRAPHQL'
    query($owner: String!, $name: String!, $number: Int!) {
      repository(owner: $owner, name: $name) {
        pullRequest(number: $number) {
          reviewThreads(first: 100) {
            nodes {
              id
              isResolved
              comments(first: 50) { nodes { databaseId } }
            }
          }
        }
      }
    }
    GRAPHQL;

        $response = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->post('https://api.github.com/graphql', [
                'query' => $query,
                'variables' => ['owner' => $owner, 'name' => $name, 'number' => $prNumber],
            ]);

        if (! $response->successful()) {
            throw new \RuntimeException(sprintf(
                'GitHub GraphQL request failed (status %d): %s',
                $response->status(),
                (string) $response->body(),
            ));
        }

        $json = (array) $response->json();

        if (isset($json['errors']) && is_array($json['errors']) && $json['errors'] !== []) {
            $first = $json['errors'][0]['message'] ?? 'unknown';
            throw new \RuntimeException("GitHub GraphQL returned errors: {$first}");
        }

        /** @var array<int, array<string, mixed>> $nodes */
        $nodes = $json['data']['repository']['pullRequest']['reviewThreads']['nodes'] ?? [];

        return array_map(
            fn (array $node): array => [
                'thread_id' => (string) $node['id'],
                'is_resolved' => (bool) $node['isResolved'],
                'comment_database_ids' => array_map(
                    fn (array $c): int => (int) $c['databaseId'],
                    $node['comments']['nodes'] ?? [],
                ),
            ],
            $nodes,
        );
    }

    /**
     * Every review thread of a pull request with its comments, for storing what reviewers said. Throws when GitHub
     * cannot answer, so an outage is never stored as a pull request without feedback.
     *
     * @return list<array{id: string, isResolved: bool, isOutdated: bool, resolvedBy: ?string, path: ?string, line: ?int, comments: list<array{id: int, author: string, authorId: ?int, authorType: ?string, body: string, url: ?string, diffHunk: ?string, createdAt: ?string, reviewId: ?int, reviewState: ?string}>}>
     */
    public function listReviewThreadsWithComments(int $installationId, string $repoSlug, int $prNumber): array
    {
        [$owner, $name] = explode('/', $repoSlug, 2);

        $query = <<<'GRAPHQL'
    query($owner: String!, $name: String!, $number: Int!, $after: String) {
      repository(owner: $owner, name: $name) {
        pullRequest(number: $number) {
          reviewThreads(first: 50, after: $after) {
            pageInfo { hasNextPage endCursor }
            nodes {
              id
              isResolved
              isOutdated
              path
              line
              originalLine
              resolvedBy { login }
              comments(first: 50) {
                nodes {
                  databaseId
                  body
                  url
                  diffHunk
                  createdAt
                  author { login __typename ... on User { databaseId } ... on Bot { databaseId } }
                  pullRequestReview { databaseId state }
                }
              }
            }
          }
        }
      }
    }
    GRAPHQL;

        $threads = [];
        $after = null;

        for ($page = 0; $page < 10; $page++) {
            $response = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))->post('https://api.github.com/graphql', [
                'query' => $query,
                'variables' => ['owner' => $owner, 'name' => $name, 'number' => $prNumber, 'after' => $after],
            ]);

            if (! $response->successful()) {
                throw new \RuntimeException(sprintf('GitHub GraphQL request failed (status %d): %s', $response->status(), (string) $response->body()));
            }

            $json = (array) $response->json();

            if (isset($json['errors']) && is_array($json['errors']) && $json['errors'] !== []) {
                throw new \RuntimeException('GitHub GraphQL returned errors: ' . ($json['errors'][0]['message'] ?? 'unknown'));
            }

            $connection = $json['data']['repository']['pullRequest']['reviewThreads'] ?? null;

            if (! is_array($connection)) {
                throw new \RuntimeException("GitHub returned no review threads for {$repoSlug}#{$prNumber}");
            }

            foreach ($connection['nodes'] ?? [] as $node) {
                $threads[] = [
                    'id' => (string) $node['id'],
                    'isResolved' => (bool) $node['isResolved'],
                    'isOutdated' => (bool) ($node['isOutdated'] ?? false),
                    'resolvedBy' => isset($node['resolvedBy']['login']) ? (string) $node['resolvedBy']['login'] : null,
                    'path' => isset($node['path']) ? (string) $node['path'] : null,
                    'line' => isset($node['line']) ? (int) $node['line'] : (isset($node['originalLine']) ? (int) $node['originalLine'] : null),
                    'comments' => array_values(array_map(fn (array $comment): array => [
                        'id' => (int) $comment['databaseId'],
                        'author' => (string) ($comment['author']['login'] ?? 'ghost'),
                        'authorId' => isset($comment['author']['databaseId']) ? (int) $comment['author']['databaseId'] : null,
                        'authorType' => isset($comment['author']['__typename']) ? (string) $comment['author']['__typename'] : null,
                        'body' => (string) ($comment['body'] ?? ''),
                        'url' => isset($comment['url']) ? (string) $comment['url'] : null,
                        'diffHunk' => isset($comment['diffHunk']) ? (string) $comment['diffHunk'] : null,
                        'createdAt' => isset($comment['createdAt']) ? (string) $comment['createdAt'] : null,
                        'reviewId' => isset($comment['pullRequestReview']['databaseId']) ? (int) $comment['pullRequestReview']['databaseId'] : null,
                        'reviewState' => isset($comment['pullRequestReview']['state']) ? strtolower((string) $comment['pullRequestReview']['state']) : null,
                    ], $node['comments']['nodes'] ?? [])),
                ];
            }

            if (! ($connection['pageInfo']['hasNextPage'] ?? false)) {
                return $threads;
            }

            $after = (string) ($connection['pageInfo']['endCursor'] ?? '');
        }

        throw new \RuntimeException("{$repoSlug}#{$prNumber} has more review threads than Yak stores");
    }

    /**
     * @return array<string, mixed>
     */
    public function replyToReviewComment(
        int $installationId,
        string $repoSlug,
        int $prNumber,
        int $parentCommentId,
        string $body,
    ): array {
        $token = $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId));

        $response = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->post(
                "https://api.github.com/repos/{$repoSlug}/pulls/{$prNumber}/comments/{$parentCommentId}/replies",
                ['body' => $body],
            );

        if (! $response->successful()) {
            throw new \RuntimeException(sprintf(
                'GitHub rejected review-comment reply (status %d): %s',
                $response->status(),
                (string) $response->body(),
            ));
        }

        /** @var array<string, mixed> */
        return $response->json();
    }

    /**
     * Replaces the body of a submitted review. Best effort: a refusal or a lost connection is logged and answered with false.
     */
    public function updatePullRequestReview(int $installationId, string $repoSlug, int $prNumber, int $reviewId, string $body): bool
    {
        try {
            $response = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
                ->put("https://api.github.com/repos/{$repoSlug}/pulls/{$prNumber}/reviews/{$reviewId}", ['body' => $body]);
        } catch (\Throwable $exception) {
            Log::warning("Could not update review {$reviewId} on {$repoSlug}#{$prNumber}: {$exception->getMessage()}");

            return false;
        }

        if (! $response->successful()) {
            Log::warning("GitHub refused to update review {$reviewId} on {$repoSlug}#{$prNumber} ({$response->status()}).");
        }

        return $response->successful();
    }

    public function dismissPullRequestReview(
        int $installationId,
        string $repoSlug,
        int $prNumber,
        int $reviewId,
        string $message,
    ): void {
        $token = $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId));

        Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->put("https://api.github.com/repos/{$repoSlug}/pulls/{$prNumber}/reviews/{$reviewId}/dismissals", [
                'message' => $message,
                'event' => 'DISMISS',
            ]);
    }

    /**
     * Same request as dismissPullRequestReview, but a non-2xx response throws
     * so callers only record the dismissal once GitHub confirmed it.
     */
    public function dismissPullRequestReviewOrFail(
        int $installationId,
        string $repoSlug,
        int $prNumber,
        int $reviewId,
        string $message,
    ): void {
        $token = $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId));

        $response = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->put("https://api.github.com/repos/{$repoSlug}/pulls/{$prNumber}/reviews/{$reviewId}/dismissals", [
                'message' => $message,
                'event' => 'DISMISS',
            ]);

        // GitHub only dismisses approvals and change requests. A comment review blocks nothing, so
        // there is nothing to dismiss and the review counts as superseded.
        if ($response->status() === 422 && str_contains((string) $response->body(), 'Can not dismiss a commented pull request review')) {
            return;
        }

        $response->throw();
    }

    /**
     * One pull request review, or null when it does not exist. Any other
     * failure throws, so an outage is not mistaken for a deleted review.
     *
     * @return array<string, mixed>|null
     */
    public function getPullRequestReview(int $installationId, string $repoSlug, int $prNumber, int $reviewId): ?array
    {
        $response = $this->installationClient(Repository::installationIdFor($repoSlug, $installationId))
            ->get("https://api.github.com/repos/{$repoSlug}/pulls/{$prNumber}/reviews/{$reviewId}");

        if ($response->status() === 404) {
            return null;
        }

        return (array) $response->throw()->json();
    }

    public function createDeployment(
        int $installationId,
        string $repoSlug,
        string $ref,
        string $environment,
        string $description = '',
    ): int {
        $token = $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId));

        $response = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->post("https://api.github.com/repos/{$repoSlug}/deployments", [
                'ref' => $ref,
                'environment' => $environment,
                'description' => $description,
                'transient_environment' => true,
                'auto_merge' => false,
                'required_contexts' => [],
            ])
            ->throw();

        return (int) $response->json('id');
    }

    public function createDeploymentStatus(
        int $installationId,
        string $repoSlug,
        int $deploymentId,
        string $state,
        ?string $environmentUrl = null,
        ?string $logUrl = null,
        string $description = '',
    ): void {
        $token = $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId));

        $payload = array_filter([
            'state' => $state,
            'environment_url' => $environmentUrl,
            'log_url' => $logUrl,
            'description' => $description,
        ]);

        Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->post("https://api.github.com/repos/{$repoSlug}/deployments/{$deploymentId}/statuses", $payload)
            ->throw();
    }

    public function deleteDeployment(int $installationId, string $repoSlug, int $deploymentId): void
    {
        $token = $this->getInstallationToken(Repository::installationIdFor($repoSlug, $installationId));

        Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->delete("https://api.github.com/repos/{$repoSlug}/deployments/{$deploymentId}")
            ->throw();
    }

    /**
     * A short-lived installation token for the agent's `gh` CLI, limited to the named repositories (short names, no
     * owner). It acts as the Yak app: it writes issues and pull requests and reads the rest of AGENT_PERMISSIONS,
     * each capped at what the installation grants. Each call mints a new token, so every agent run gets the full hour.
     *
     * @param  list<string>  $repositoryNames  at least one; an empty list would reach every repository of the installation
     */
    public function getAgentInstallationToken(int $installationId, array $repositoryNames, bool $isReadOnly = false): string
    {
        $granted = $this->installationPermissions($installationId);
        $permissions = [];

        foreach (self::AGENT_PERMISSIONS as $name => $level) {
            if (isset($granted[$name])) {
                $permissions[$name] = ! $isReadOnly && $level === 'write' && $granted[$name] === 'write' ? 'write' : 'read';
            }
        }

        // An empty permissions object would mint a token with every permission the app holds.
        if ($permissions === []) {
            throw new \RuntimeException("GitHub installation {$installationId} grants none of the agent permissions");
        }

        return $this->getScopedInstallationToken($installationId, $repositoryNames, $permissions);
    }

    /** The login of the account the installation belongs to. */
    public function installationAccountLogin(int $installationId): string
    {
        return (string) Http::withToken($this->generateJwt())
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->throw()
            ->get("https://api.github.com/app/installations/{$installationId}")
            ->json('account.login', '');
    }

    /**
     * The permissions the installation has accepted, as permission name to `read`, `write` or `admin`.
     *
     * @return array<string, string>
     */
    public function installationPermissions(int $installationId): array
    {
        return Cache::remember(
            "github-installation-permissions:{$installationId}",
            self::INSTALLATION_PERMISSIONS_CACHE_SECONDS,
            fn (): array => (array) Http::withToken($this->generateJwt())
                ->withHeaders(['Accept' => 'application/vnd.github+json'])
                ->throw()
                ->get("https://api.github.com/app/installations/{$installationId}")
                ->json('permissions', []),
        );
    }

    /**
     * A short-lived installation token limited to the named repositories (short
     * names, no owner) and permissions. The response is checked against the
     * request, and anything wider than asked for throws, so a token is never
     * installation-wide by accident.
     *
     * @param  list<string>  $repositoryNames
     * @param  array<string, string>  $permissions  permission name to `read`, `write` or `admin`
     */
    public function getScopedInstallationToken(int $installationId, array $repositoryNames, array $permissions): string
    {
        if ($repositoryNames === [] || $permissions === []) {
            throw new \RuntimeException('A scoped GitHub token needs at least one repository and one permission');
        }

        $response = Http::withToken($this->generateJwt())
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->throw()
            ->post("https://api.github.com/app/installations/{$installationId}/access_tokens", [
                'repositories' => $repositoryNames,
                'permissions' => $permissions,
            ]);

        $token = $response->json('token');

        if (! is_string($token) || $token === '') {
            throw new \RuntimeException("GitHub returned an empty scoped installation token for installation {$installationId}");
        }

        $this->assertTokenIsScoped($response->json(), $repositoryNames, $permissions);

        return $token;
    }

    /** Ends a token before its hour is over. GitHub answers 401 for one that ended already. */
    public function revokeInstallationToken(string $token): void
    {
        $response = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->delete('https://api.github.com/installation/token');

        if ($response->status() !== 401) {
            $response->throw();
        }
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @param  list<string>  $repositoryNames
     * @param  array<string, string>  $permissions
     */
    private function assertTokenIsScoped(?array $body, array $repositoryNames, array $permissions): void
    {
        $levels = ['read' => 1, 'write' => 2, 'admin' => 3];
        $allowedNames = array_map('strtolower', $repositoryNames);
        $returnedNames = array_map(fn (mixed $repository): string => strtolower((string) (is_array($repository) ? ($repository['name'] ?? '') : '')), (array) ($body['repositories'] ?? []));

        if (($body['repository_selection'] ?? null) !== 'selected' || $returnedNames === [] || array_diff($returnedNames, $allowedNames) !== []) {
            throw new \RuntimeException('GitHub returned a token that is not limited to the requested repositories');
        }

        $returnedPermissions = $body['permissions'] ?? null;

        if (! is_array($returnedPermissions)) {
            throw new \RuntimeException('GitHub returned a token without a permission list');
        }

        foreach ($returnedPermissions as $name => $level) {
            if (($levels[$level] ?? PHP_INT_MAX) > ($levels[$permissions[$name] ?? ''] ?? 0)) {
                throw new \RuntimeException("GitHub returned a token with wider permissions than requested ({$name})");
            }
        }
    }

    private function requestInstallationToken(int $installationId, bool $isTimeBounded = false): string
    {
        $jwt = $this->generateJwt();

        $response = Http::withToken($jwt)
            ->when($isTimeBounded, fn (PendingRequest $request) => $request->connectTimeout(2)->timeout(3))
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->throw()
            ->post("https://api.github.com/app/installations/{$installationId}/access_tokens");

        $token = $response->json('token');
        $expiresAt = $response->json('expires_at');

        if (! is_string($token) || $token === '' || ! is_string($expiresAt) || $expiresAt === '') {
            throw new \RuntimeException("GitHub returned an empty installation token for installation {$installationId}");
        }

        GitHubInstallationToken::updateOrCreate(
            ['installation_id' => $installationId],
            [
                'token' => $token,
                'expires_at' => now()->parse($expiresAt)->subSeconds(self::TOKEN_BUFFER_SECONDS),
            ]
        );

        return $token;
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
