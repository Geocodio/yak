<?php

namespace App\Channels\Linear;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Small GraphQL client for reading Linear data that
 * `AgentSessionEvent.created` webhook payloads don't include: issue
 * labels, issue metadata, and the people behind an agent session.
 * Kept separate from `NotificationDriver` (which is write-only) so
 * the concerns don't drift.
 */
class IssueFetcher
{
    use ResolvesLinearAccessToken;

    private const GRAPHQL_ENDPOINT = 'https://api.linear.app/graphql';

    private const TIMEOUT_SECONDS = 3;

    private const UPLOAD_TIMEOUT_SECONDS = 5;

    /**
     * Return the lowercased label names for a Linear issue, or null
     * when we can't reach Linear (no active connection, OAuth refresh
     * failed, network error, etc.). Callers should treat null as "we
     * don't know" and fall back to whatever the webhook payload
     * already told us.
     *
     * @return list<string>|null
     */
    public function labelNames(string $identifier): ?array
    {
        $accessToken = $this->resolveAccessToken();
        if ($accessToken === null || $identifier === '') {
            return null;
        }

        try {
            $response = Http::withToken($accessToken)
                ->timeout(self::TIMEOUT_SECONDS)
                ->post(self::GRAPHQL_ENDPOINT, [
                    'query' => 'query($id: String!) { issue(id: $id) { labels { nodes { name } } } }',
                    'variables' => ['id' => $identifier],
                ]);
        } catch (\Throwable $e) {
            Log::channel('yak')->warning('LinearIssueFetcher: label query failed', [
                'identifier' => $identifier,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        /** @var array<int, array{name?: string}>|null $nodes */
        $nodes = $response->json('data.issue.labels.nodes');
        if (! is_array($nodes)) {
            return null;
        }

        $names = [];
        foreach ($nodes as $node) {
            $name = is_array($node) ? ($node['name'] ?? null) : null;
            if (is_string($name) && $name !== '') {
                $names[] = strtolower($name);
            }
        }

        return $names;
    }

    /**
     * The human who started an agent session and the issue's assignee.
     * Linear keeps the human assignee when an issue is delegated to an
     * agent, so the assignee is the person responsible for the outcome.
     * Emails map people to Yak users; a missing email leaves that person
     * unmatched. Returns null when Linear is unreachable.
     *
     * @return array{creator: string|null, assignee: string|null, creator_id: string|null, creator_email: string|null, assignee_email: string|null}|null
     */
    public function sessionPeople(string $sessionId): ?array
    {
        $accessToken = $this->resolveAccessToken();
        if ($accessToken === null || $sessionId === '') {
            return null;
        }

        try {
            $response = Http::withToken($accessToken)
                ->timeout(self::TIMEOUT_SECONDS)
                ->post(self::GRAPHQL_ENDPOINT, [
                    'query' => 'query($id: String!) { agentSession(id: $id) { creator { id name email } issue { assignee { name email app } } } }',
                    'variables' => ['id' => $sessionId],
                ]);
        } catch (\Throwable $e) {
            Log::channel('yak')->warning('LinearIssueFetcher: session people query failed', [
                'session_id' => $sessionId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if (! $response->successful() || ! is_array($response->json('data.agentSession'))) {
            return null;
        }

        $creator = $response->json('data.agentSession.creator');
        $assignee = $response->json('data.agentSession.issue.assignee');
        $assignee = is_array($assignee) && ($assignee['app'] ?? false) !== true ? $assignee : [];
        $creator = is_array($creator) ? $creator : [];

        return [
            'creator' => self::filledString($creator['name'] ?? null),
            'assignee' => self::filledString($assignee['name'] ?? null),
            'creator_id' => self::filledString($creator['id'] ?? null),
            'creator_email' => self::filledString($creator['email'] ?? null),
            'assignee_email' => self::filledString($assignee['email'] ?? null),
        ];
    }

    /**
     * Fetch issue metadata for review context (title, description, url).
     * Returns null when Linear is unavailable or the issue isn't found.
     *
     * @return array{identifier: string, title: string, description: string, url: string}|null
     */
    public function fetch(string $identifier): ?array
    {
        $accessToken = $this->resolveAccessToken();
        if ($accessToken === null || $identifier === '') {
            return null;
        }

        try {
            $response = Http::withToken($accessToken)
                ->timeout(self::TIMEOUT_SECONDS)
                ->post(self::GRAPHQL_ENDPOINT, [
                    'query' => 'query($id: String!) { issue(id: $id) { identifier title description url } }',
                    'variables' => ['id' => $identifier],
                ]);
        } catch (\Throwable $e) {
            Log::channel('yak')->warning('LinearIssueFetcher: fetch failed', [
                'identifier' => $identifier,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        /** @var array<string, mixed>|null $issue */
        $issue = $response->json('data.issue');
        if (! is_array($issue)) {
            return null;
        }

        return [
            'identifier' => (string) ($issue['identifier'] ?? $identifier),
            'title' => (string) ($issue['title'] ?? ''),
            'description' => (string) ($issue['description'] ?? ''),
            'url' => (string) ($issue['url'] ?? ''),
        ];
    }

    /**
     * The description and the comments of an issue, oldest comment first. Null when Linear cannot say.
     *
     * @return array{title: string, description: string, comments: list<array{author: string, createdAt: string, body: string}>}|null
     */
    public function fetchWithComments(string $identifier): ?array
    {
        $accessToken = $this->resolveAccessToken();

        if ($accessToken === null) {
            return null;
        }

        try {
            $issue = Http::withToken($accessToken)->timeout(self::TIMEOUT_SECONDS)->post(self::GRAPHQL_ENDPOINT, [
                'query' => 'query($id: String!) { issue(id: $id) { title description comments(last: 30) { nodes { body createdAt user { name } } } } }',
                'variables' => ['id' => $identifier],
            ])->json('data.issue');
        } catch (\Throwable $e) {
            Log::channel('yak')->warning('LinearIssueFetcher: fetch with comments failed', ['identifier' => $identifier, 'error' => $e->getMessage()]);

            return null;
        }

        if (! is_array($issue)) {
            return null;
        }

        $comments = array_map(fn (array $comment): array => [
            'author' => (string) ($comment['user']['name'] ?? 'someone'),
            'createdAt' => (string) ($comment['createdAt'] ?? ''),
            'body' => (string) ($comment['body'] ?? ''),
        ], array_values((array) data_get($issue, 'comments.nodes', [])));
        usort($comments, fn (array $first, array $second): int => strcmp($first['createdAt'], $second['createdAt']));

        return ['title' => (string) ($issue['title'] ?? ''), 'description' => (string) ($issue['description'] ?? ''), 'comments' => $comments];
    }

    /**
     * The bytes of a file on Linear's upload host, or null when it cannot be
     * read or is over the attachment limit. The access token only ever goes
     * to that host, and redirects are not followed. The token reads a file
     * after the signature in its URL has expired.
     */
    public function downloadUpload(string $url): ?string
    {
        $accessToken = $this->resolveAccessToken();
        if ($accessToken === null || ! IssueImages::isUpload($url)) {
            return null;
        }

        try {
            $response = Http::withToken($accessToken)
                ->withOptions(['allow_redirects' => false])
                ->connectTimeout(self::TIMEOUT_SECONDS)
                ->timeout(self::UPLOAD_TIMEOUT_SECONDS)
                ->get(Str::before($url, '?'));
        } catch (\Throwable $e) {
            Log::channel('yak')->warning('LinearIssueFetcher: upload download failed', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if (! $response->successful() || strlen($response->body()) > (int) config('yak.attachments.max_file_kb') * 1024) {
            return null;
        }

        return $response->body();
    }

    public function hasLabel(string $identifier, string $labelName): bool
    {
        $names = $this->labelNames($identifier);
        if ($names === null) {
            return false;
        }

        return in_array(strtolower($labelName), $names, true);
    }

    private static function filledString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    protected function refreshFailureLogChannel(): ?string
    {
        return 'yak';
    }

    protected function refreshFailureContextKey(): string
    {
        return 'error';
    }

    protected function refreshFailureLogMessage(): string
    {
        return 'LinearIssueFetcher: OAuth refresh failed';
    }
}
