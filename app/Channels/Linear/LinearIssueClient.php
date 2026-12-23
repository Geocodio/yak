<?php

namespace App\Channels\Linear;

use App\DataTransferObjects\LinearIssueSnapshot;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Reads and updates Linear tickets for thread linking. Every method returns
 * null, false or an empty list when Linear is not connected or refuses the
 * request, and logs a warning instead of throwing.
 */
class LinearIssueClient
{
    use ResolvesLinearAccessToken;

    /**
     * Whether the last refused request failed only because Linear has no such entity.
     */
    private bool $lastErrorWasEntityNotFound = false;

    private const GRAPHQL_ENDPOINT = 'https://api.linear.app/graphql';

    private const REQUEST_TIMEOUT_SECONDS = 3;

    private const ISSUE_FIELDS = 'id identifier title url createdAt team { id } state { name type } assignee { name email }';

    /**
     * Find a ticket by UUID, identifier (ENG-42) or Linear issue link.
     */
    public function find(string $reference): ?LinearIssueSnapshot
    {
        $id = $this->issueIdFrom(trim($reference));
        if ($id === null) {
            return null;
        }

        $node = $this->request('query($id: String!) { issue(id: $id) { ' . self::ISSUE_FIELDS . ' } }', ['id' => $id], 'data.issue');

        return is_array($node) && isset($node['id']) ? LinearIssueSnapshot::fromGraphql($node) : null;
    }

    /**
     * Like {@see find()}, but tells a ticket Linear says does not exist from a request that failed.
     */
    public function lookup(string $reference): LinearIssueLookup
    {
        $id = $this->issueIdFrom(trim($reference));
        $json = $id === null ? null : $this->post('query($id: String!) { issue(id: $id) { ' . self::ISSUE_FIELDS . ' } }', ['id' => $id]);

        if ($json === null) {
            return $this->lastErrorWasEntityNotFound ? LinearIssueLookup::gone() : LinearIssueLookup::failed();
        }

        $node = data_get($json, 'data.issue');

        return is_array($node) && isset($node['id']) ? LinearIssueLookup::found(LinearIssueSnapshot::fromGraphql($node)) : LinearIssueLookup::gone();
    }

    /**
     * Whether the text is a UUID, an identifier (ENG-42) or a Linear issue link.
     */
    public function isReference(string $reference): bool
    {
        return $this->issueIdFrom(trim($reference)) !== null;
    }

    /**
     * @return list<LinearIssueSnapshot>
     */
    public function search(string $text, int $limit = 8): array
    {
        try {
            return $this->searchOrFail($text, $limit);
        } catch (RuntimeException) {
            return [];
        }
    }

    /**
     * Like {@see search()}, but a request that failed throws instead of reading as no results.
     *
     * @return list<LinearIssueSnapshot>
     *
     * @throws RuntimeException
     */
    public function searchOrFail(string $text, int $limit = 8): array
    {
        if (trim($text) === '') {
            return [];
        }

        $json = $this->post(
            'query($term: String!, $first: Int) { searchIssues(term: $term, first: $first) { nodes { ' . self::ISSUE_FIELDS . ' } } }',
            ['term' => $text, 'first' => $limit],
        );
        $nodes = $json === null ? null : data_get($json, 'data.searchIssues.nodes');

        return is_array($nodes) ? array_values(array_map(LinearIssueSnapshot::fromGraphql(...), $nodes)) : throw new RuntimeException('Linear search failed.');
    }

    /**
     * The workspace's URL key and the keys of its teams: what a ticket name such as ENG-42 needs to become a link.
     *
     * @return array{urlKey: string, teamKeys: list<string>}
     *
     * @throws RuntimeException
     */
    public function ticketNamesOrFail(): array
    {
        // shortcut: one page of 250 teams, the most Linear returns at once; follow the cursor when a workspace has more.
        $json = $this->post('query { organization { urlKey } teams(first: 250) { nodes { key } } }', []);
        $urlKey = data_get($json, 'data.organization.urlKey');
        $teamKeys = data_get($json, 'data.teams.nodes.*.key');

        return is_string($urlKey) && is_array($teamKeys)
            ? ['urlKey' => $urlKey, 'teamKeys' => array_values(array_filter($teamKeys, is_string(...)))]
            : throw new RuntimeException('Linear did not return its teams.');
    }

    /**
     * Everything the hover card of a ticket shows, as Linear returns it; null when Linear has no such ticket.
     *
     * @return array<string, mixed>|null
     *
     * @throws RuntimeException
     */
    public function detailsOrFail(string $identifier): ?array
    {
        $json = $this->post(
            'query($id: String!) { issue(id: $id) { identifier title description priority priorityLabel estimate createdAt updatedAt state { name type } assignee { name } labels { nodes { name } } } }',
            ['id' => $identifier],
        );

        if ($json === null && ! $this->lastErrorWasEntityNotFound) {
            throw new RuntimeException('Linear could not be reached.');
        }

        $issue = data_get($json, 'data.issue');

        return is_array($issue) ? $issue : null;
    }

    /**
     * Attach the thread link to the ticket and return the attachment id.
     */
    public function addThreadAttachment(string $issueId, string $title, string $url): ?string
    {
        $payload = $this->request(
            'mutation($input: AttachmentCreateInput!) { attachmentCreate(input: $input) { success attachment { id } } }',
            ['input' => ['issueId' => $issueId, 'title' => $title, 'url' => $url]],
            'data.attachmentCreate',
            successPath: 'data.attachmentCreate.success',
        );

        return is_array($payload) ? ($payload['attachment']['id'] ?? null) : null;
    }

    public function removeAttachment(string $attachmentId): bool
    {
        return $this->request(
            'mutation($id: String!) { attachmentDelete(id: $id) { success } }',
            ['id' => $attachmentId],
            'data.attachmentDelete',
            successPath: 'data.attachmentDelete.success',
        ) !== null;
    }

    public function setState(string $issueId, string $stateId): bool
    {
        return $this->updateIssue($issueId, ['stateId' => $stateId]);
    }

    public function setAssignee(string $issueId, string $userEmail): bool
    {
        $users = $this->request(
            'query($email: String!) { users(filter: { email: { eqIgnoreCase: $email } }) { nodes { id } } }',
            ['email' => $userEmail],
            'data.users.nodes',
        );
        $userId = is_array($users) ? ($users[0]['id'] ?? null) : null;

        return $userId !== null && $this->updateIssue($issueId, ['assigneeId' => $userId]);
    }

    /**
     * Start an agent session on the ticket and return its id.
     */
    public function openAgentSession(string $issueId): ?string
    {
        $payload = $this->request(
            'mutation($input: AgentSessionCreateOnIssue!) { agentSessionCreateOnIssue(input: $input) { success agentSession { id } } }',
            ['input' => ['issueId' => $issueId]],
            'data.agentSessionCreateOnIssue',
            successPath: 'data.agentSessionCreateOnIssue.success',
        );

        return is_array($payload) ? ($payload['agentSession']['id'] ?? null) : null;
    }

    /**
     * @param  array<string, string>  $input
     */
    private function updateIssue(string $issueId, array $input): bool
    {
        $variables = ['issueId' => $issueId, ...$input];
        $declarations = collect($input)->keys()->map(fn (string $key): string => "\${$key}: String!")->implode(', ');
        $assignments = collect($input)->keys()->map(fn (string $key): string => "{$key}: \${$key}")->implode(', ');

        return $this->request(
            "mutation(\$issueId: String!, {$declarations}) { issueUpdate(id: \$issueId, input: { {$assignments} }) { success } }",
            $variables,
            'data.issueUpdate',
            successPath: 'data.issueUpdate.success',
        ) !== null;
    }

    /**
     * Run a GraphQL operation and return the value at $resultPath, or null
     * when there is no connection, the call fails, the response carries
     * GraphQL errors, or $successPath is present and not true.
     *
     * @param  array<string, mixed>  $variables
     */
    private function request(string $query, array $variables, string $resultPath, ?string $successPath = null): mixed
    {
        $json = $this->post($query, $variables);

        if ($json === null) {
            return null;
        }

        if ($successPath !== null && data_get($json, $successPath) !== true) {
            Log::warning('LinearIssueClient: Linear reported no success', ['operation' => $resultPath]);

            return null;
        }

        return data_get($json, $resultPath);
    }

    /**
     * The decoded response of a GraphQL operation, or null when there is no connection, the call fails or the
     * response carries GraphQL errors.
     *
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>|null
     */
    private function post(string $query, array $variables): ?array
    {
        $this->lastErrorWasEntityNotFound = false;

        $accessToken = $this->resolveAccessToken();
        if ($accessToken === null) {
            return null;
        }

        try {
            $response = Http::withToken($accessToken)->connectTimeout(self::REQUEST_TIMEOUT_SECONDS)->timeout(self::REQUEST_TIMEOUT_SECONDS)->post(self::GRAPHQL_ENDPOINT, [
                'query' => $query,
                'variables' => $variables,
            ]);
        } catch (ConnectionException $e) {
            Log::warning('LinearIssueClient: request failed', ['message' => $e->getMessage()]);

            return null;
        }

        if (! $response->successful() || ! empty($response->json('errors'))) {
            $errors = $response->json('errors');
            $this->lastErrorWasEntityNotFound = is_array($errors) && in_array(true, array_map(
                fn (mixed $error): bool => is_array($error) && str_starts_with((string) ($error['message'] ?? ''), 'Entity not found'),
                $errors,
            ), true);

            Log::warning('LinearIssueClient: Linear refused the request', [
                'status' => $response->status(),
                'errors' => $response->json('errors'),
            ]);

            return null;
        }

        return (array) $response->json();
    }

    private function issueIdFrom(string $reference): ?string
    {
        if (preg_match('#^https://linear\.app/[^/]+/issue/([A-Z][A-Z0-9]*-\d+)(?:/|$)#i', $reference, $matches) === 1) {
            return strtoupper($matches[1]);
        }

        $isIdentifier = preg_match('/^[A-Z][A-Z0-9]*-\d+$/i', $reference) === 1;
        $isUuid = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $reference) === 1;

        if ($isUuid) {
            return $reference;
        }

        return $isIdentifier ? strtoupper($reference) : null;
    }
}
