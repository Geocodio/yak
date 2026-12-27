<?php

namespace App\Channels\Linear;

use App\DataTransferObjects\LinearIssueSnapshot;
use App\Services\Linear\LinearTickets;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Reads and updates Linear tickets for thread linking. Every method returns
 * null, false or an empty list when Linear is not connected or refuses the
 * request, and logs a warning instead of throwing. A method named `OrFail` throws.
 *
 * @phpstan-import-type RawList from LinearTickets
 * @phpstan-import-type LinearTicketText from LinearTickets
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

    /** For reads of a whole list, which only queued jobs do. */
    private const LIST_TIMEOUT_SECONDS = 15;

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
     * The open tickets of a person, the ones they finished in the running cycle, and the open ones without an assignee
     * in their teams. A person Linear does not know has no name in the answer, and no tickets.
     *
     * @return RawList
     *
     * @throws RuntimeException
     */
    public function ticketsOrFail(string $email, bool $isPublicOnly): array
    {
        $who = $this->post(
            'query($email: String!) { organization { urlKey } users(first: 1, filter: { email: { eqIgnoreCase: $email }, active: { eq: true } }) { nodes { id name teams(first: 50) { nodes { id key name visibility cyclesEnabled activeCycle { name number endsAt } cycles(first: 1, filter: { isNext: { eq: true } }) { nodes { name number startsAt } } } } } } }',
            ['email' => $email],
            self::LIST_TIMEOUT_SECONDS,
        ) ?? throw new RuntimeException('Linear could not be reached.');
        $urlKey = (string) data_get($who, 'data.organization.urlKey');
        $person = data_get($who, 'data.users.nodes.0');

        if (! is_array($person)) {
            return ['person' => null, 'urlKey' => $urlKey, 'teams' => [], 'tickets' => [], 'hasMore' => false];
        }

        $teams = array_values(array_filter($person['teams']['nodes'] ?? [], fn (array $team): bool => ! $isPublicOnly || $team['visibility'] === 'public'));
        $label = fn (array $cycle): string => filled($cycle['name'] ?? null) ? (string) $cycle['name'] : "Cycle {$cycle['number']}";
        $list = [
            'person' => (string) $person['name'],
            'urlKey' => $urlKey,
            'teams' => array_map(function (array $team) use ($label): array {
                $active = $team['activeCycle'] ?? null;
                $next = $team['cycles']['nodes'][0] ?? null;

                return [
                    'key' => (string) $team['key'],
                    'name' => (string) $team['name'],
                    'hasCycles' => $team['cyclesEnabled'] === true,
                    'active' => $active === null ? null : ['label' => $label($active), 'endsAt' => (string) $active['endsAt']],
                    'next' => $next === null ? null : ['label' => $label($next), 'startsAt' => (string) $next['startsAt']],
                ];
            }, $teams),
            'tickets' => [],
            'hasMore' => false,
        ];

        if ($teams === []) {
            return $list;
        }

        // shortcut: the first 100 of each kind and 50 unassigned outside these two cycles, as the list says when there are more; follow the cursor when teams reach that.
        $fields = 'pageInfo { hasNextPage } nodes { id identifier title url priority estimate team { key } state { name type } project { name } cycle { isActive isNext } }';
        $isOpen = 'state: { type: { nin: ["completed", "canceled", "duplicate"] } }';
        $found = $this->post(
            'query($user: ID!, $teams: [ID!]!) {'
            . " mine: issues(first: 100, orderBy: updatedAt, filter: { assignee: { id: { eq: \$user } }, team: { id: { in: \$teams } }, {$isOpen} }) { {$fields} }"
            . " done: issues(first: 100, orderBy: updatedAt, filter: { assignee: { id: { eq: \$user } }, team: { id: { in: \$teams } }, cycle: { isActive: { eq: true } }, state: { type: { eq: \"completed\" } } }) { {$fields} }"
            . " free: issues(first: 100, orderBy: updatedAt, filter: { assignee: { null: true }, team: { id: { in: \$teams } }, {$isOpen}, or: [{ cycle: { isActive: { eq: true } } }, { cycle: { isNext: { eq: true } } }] }) { {$fields} }"
            . " rest: issues(first: 50, orderBy: updatedAt, filter: { assignee: { null: true }, team: { id: { in: \$teams } }, {$isOpen}, or: [{ cycle: { null: true } }, { cycle: { isActive: { eq: false }, isNext: { eq: false } } }] }) { {$fields} } }",
            ['user' => $person['id'], 'teams' => array_column($teams, 'id')],
            self::LIST_TIMEOUT_SECONDS,
        ) ?? throw new RuntimeException('Linear could not be reached.');

        $publicKeys = array_column(array_filter($teams, fn (array $team): bool => $team['visibility'] === 'public'), 'key');

        foreach (['mine', 'done', 'free', 'rest'] as $kind) {
            $list['hasMore'] = $list['hasMore'] || data_get($found, "data.{$kind}.pageInfo.hasNextPage") === true;

            foreach (data_get($found, "data.{$kind}.nodes") ?? [] as $node) {
                $list['tickets'][] = [
                    'id' => (string) $node['id'],
                    'identifier' => (string) $node['identifier'],
                    'title' => (string) $node['title'],
                    'url' => (string) $node['url'],
                    'priority' => (int) ($node['priority'] ?? 0),
                    'estimate' => $node['estimate'] ?? null,
                    'teamKey' => (string) $node['team']['key'],
                    'stateName' => (string) $node['state']['name'],
                    'stateType' => (string) $node['state']['type'],
                    'projectName' => $node['project']['name'] ?? null,
                    'cycle' => match (true) {
                        ($node['cycle']['isActive'] ?? false) === true => 'active',
                        ($node['cycle']['isNext'] ?? false) === true => 'next',
                        default => null,
                    },
                    'isMine' => in_array($kind, ['mine', 'done'], true),
                    'isTeamPrivate' => ! in_array($node['team']['key'], $publicKeys, true),
                ];
            }
        }

        return $list;
    }

    /**
     * A ticket with everything a person wrote in it, the oldest comment first; null when Linear has no such ticket. One
     * that moved to another team answers to its old identifier too, but that team may be closed to whoever asks.
     *
     * @return LinearTicketText|null
     *
     * @throws RuntimeException
     */
    public function ticketTextOrFail(string $identifier): ?array
    {
        $json = $this->post(
            'query($id: String!) { issue(id: $id) { identifier title url description assignee { name email } labels { nodes { name } } comments(first: 50) { nodes { body createdAt user { name } botActor { name } } } } }',
            ['id' => $identifier],
            self::LIST_TIMEOUT_SECONDS,
        );

        if ($json === null && ! $this->lastErrorWasEntityNotFound) {
            throw new RuntimeException('Linear could not be reached.');
        }

        $issue = data_get($json, 'data.issue');

        if (! is_array($issue) || $issue['identifier'] !== $identifier) {
            return null;
        }

        $comments = array_map(fn (array $comment): array => [
            'author' => (string) ($comment['user']['name'] ?? $comment['botActor']['name'] ?? 'Somebody'),
            'body' => (string) $comment['body'],
            'createdAt' => (string) $comment['createdAt'],
        ], $issue['comments']['nodes'] ?? []);
        usort($comments, fn (array $first, array $second): int => $first['createdAt'] <=> $second['createdAt']);

        return [
            'identifier' => (string) $issue['identifier'],
            'title' => (string) $issue['title'],
            'url' => (string) $issue['url'],
            'description' => (string) ($issue['description'] ?? ''),
            'assigneeName' => $issue['assignee']['name'] ?? null,
            'assigneeEmail' => $issue['assignee']['email'] ?? null,
            'labels' => array_column($issue['labels']['nodes'] ?? [], 'name'),
            'comments' => $comments,
        ];
    }

    /**
     * @return list<array{name: string, email: string}>
     *
     * @throws RuntimeException
     */
    public function peopleOrFail(): array
    {
        // shortcut: one page of 250 people, the most Linear returns at once; follow the cursor when a workspace has more.
        $people = data_get($this->post('query { users(first: 250, filter: { active: { eq: true }, app: { eq: false } }) { nodes { name email } } }', [], self::LIST_TIMEOUT_SECONDS), 'data.users.nodes');

        return is_array($people)
            ? array_values(collect($people)->map(fn (array $person): array => ['name' => (string) $person['name'], 'email' => (string) $person['email']])->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->all())
            : throw new RuntimeException('Linear could not be reached.');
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
    private function post(string $query, array $variables, int $timeoutSeconds = self::REQUEST_TIMEOUT_SECONDS): ?array
    {
        $this->lastErrorWasEntityNotFound = false;

        $accessToken = $this->resolveAccessToken();
        if ($accessToken === null) {
            return null;
        }

        try {
            $response = Http::withToken($accessToken)->connectTimeout(self::REQUEST_TIMEOUT_SECONDS)->timeout($timeoutSeconds)->post(self::GRAPHQL_ENDPOINT, [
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
