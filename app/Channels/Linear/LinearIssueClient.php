<?php

namespace App\Channels\Linear;

use App\DataTransferObjects\LinearIssueSnapshot;
use App\DataTransferObjects\LinearProjectSnapshot;
use App\Services\Linear\LinearTickets;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Reads and updates Linear tickets for thread linking. Every method returns
 * null, false or an empty list when Linear is not connected or refuses the
 * request, and logs a warning instead of throwing. A method named `OrFail` throws.
 *
 * @phpstan-import-type RawList from LinearTickets
 * @phpstan-import-type LinearTicketText from LinearTickets
 * @phpstan-import-type RelatedTicket from LinearTickets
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

    /** The most tickets that Linear gives on one page and still allows with the fields of the list. */
    private const TICKETS_PER_PAGE = 250;

    /** shortcut: at most 1,500 tickets after the first pages, which also bounds the size of the start screen; search in Linear when teams reach that. */
    private const MAX_MORE_PAGES = 6;

    /** When the list stops asking for more pages, so that its job ends in time. */
    private const MORE_PAGES_SECONDS = 30;

    /** How many tickets that a text links to show their title and state. */
    private const MAX_MENTIONS = 30;

    /** A ticket that another one names: enough to show it as Linear does, and to say who may see it. */
    private const RELATED_FIELDS = 'identifier title url team { key visibility } state { name type color }';

    private const PROJECT_FIELDS = 'id name url status { type } teams(first: 10) { nodes { visibility } }';

    private const ISSUE_FIELDS = 'id identifier title url createdAt team { id key visibility } state { name type } assignee { name email }';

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
     * The tickets a pull request belongs to: the ones Linear has the pull request attached to, then those its own text
     * names. A name counts only with the key of a team, because UTF-8 looks like a ticket too.
     *
     * @param  list<string>  $named  what looks like a ticket in the text of the pull request
     * @return list<string>
     *
     * @throws RuntimeException
     */
    public function ticketsOfPullRequestOrFail(string $url, array $named): array
    {
        $json = $this->post('query($url: String!) { attachmentsForURL(url: $url) { nodes { issue { identifier } } } teams(first: 250) { nodes { key } } }', ['url' => $url]);
        $teamKeys = data_get($json, 'data.teams.nodes.*.key');

        if (! is_array($teamKeys)) {
            throw new RuntimeException('Linear could not be reached.');
        }

        return array_values(array_unique([
            ...array_filter((array) data_get($json, 'data.attachmentsForURL.nodes.*.issue.identifier'), is_string(...)),
            ...array_filter($named, fn (string $identifier): bool => in_array(Str::beforeLast($identifier, '-'), $teamKeys, true)),
        ]));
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
        $startedAt = now();
        $who = $this->post(
            'query($email: String!) { organization { urlKey } users(first: 1, filter: { email: { eqIgnoreCase: $email }, active: { eq: true } }) { nodes { id name teams(first: 50) { nodes { id key name visibility cyclesEnabled activeCycle { name number endsAt } cycles(first: 1, filter: { isNext: { eq: true } }) { nodes { name number startsAt } } states(first: 20, filter: { type: { eq: "started" } }) { nodes { name position } } } } } } }',
            ['email' => $email],
            self::LIST_TIMEOUT_SECONDS,
        ) ?? throw new RuntimeException('Linear could not be reached.');
        $urlKey = (string) data_get($who, 'data.organization.urlKey');
        $person = data_get($who, 'data.users.nodes.0');

        if (! is_array($person)) {
            return ['person' => null, 'urlKey' => $urlKey, 'teams' => [], 'tickets' => [], 'cutOff' => []];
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
            'cutOff' => [],
        ];

        if ($teams === []) {
            return $list;
        }

        $startedStates = [];

        foreach ($teams as $team) {
            $states = $team['states']['nodes'] ?? [];
            usort($states, fn (array $first, array $second): int => $first['position'] <=> $second['position']);
            $startedStates[$team['key']] = array_column($states, 'name');
        }

        // Linear refuses a query above 10,000 points. The first one has about 7,900, most of them for the labels and the pull requests, and a page after it about 5,700.
        $fields = 'pageInfo { hasNextPage endCursor } nodes { id identifier title url priority estimate createdAt updatedAt team { key } state { name type color position } project { name } parent { identifier } cycle { isActive isNext name number startsAt endsAt } labels(first: 5) { nodes { name color } } attachments(first: 5, filter: { url: { contains: "/pull/" } }) { nodes { title url metadata } } }';
        $isOpen = 'state: { type: { nin: ["completed", "canceled", "duplicate"] } }';
        $isOwn = 'assignee: { id: { eq: $user } }, team: { id: { in: $teams } }';
        $isFree = 'assignee: { null: true }, team: { id: { in: $teams } }';
        $filters = [
            'mine' => "{$isOwn}, {$isOpen}",
            'done' => "{$isOwn}, cycle: { isActive: { eq: true } }, state: { type: { eq: \"completed\" } }",
            'free' => "{$isFree}, {$isOpen}, or: [{ cycle: { isActive: { eq: true } } }, { cycle: { isNext: { eq: true } } }]",
            'rest' => "{$isFree}, {$isOpen}, or: [{ cycle: { null: true } }, { cycle: { isActive: { eq: false }, isNext: { eq: false } } }]",
        ];
        $part = fn (string $kind, string $page): string => " {$kind}: issues({$page}, orderBy: updatedAt, filter: { {$filters[$kind]} }) { {$fields} }";
        $variables = ['user' => $person['id'], 'teams' => array_column($teams, 'id')];
        $found = $this->post(
            'query($user: ID!, $teams: [ID!]!) {' . $part('mine', 'first: 100') . $part('done', 'first: 100') . $part('free', 'first: 100') . $part('rest', 'first: 50') . ' }',
            $variables,
            self::LIST_TIMEOUT_SECONDS,
        ) ?? throw new RuntimeException('Linear could not be reached.');

        $publicKeys = array_column(array_filter($teams, fn (array $team): bool => $team['visibility'] === 'public'), 'key');

        $morePages = 0;
        $tickets = [];

        foreach (array_keys($filters) as $kind) {
            $nodes = data_get($found, "data.{$kind}.nodes") ?? [];
            $pageInfo = data_get($found, "data.{$kind}.pageInfo");

            while (($pageInfo['hasNextPage'] ?? false) === true) {
                $page = $morePages < self::MAX_MORE_PAGES && $startedAt->diffInSeconds(now()) < self::MORE_PAGES_SECONDS ? $this->post(
                    // Linear refuses a query that declares a variable and does not use it.
                    'query(' . (str_contains($filters[$kind], '$user') ? '$user: ID!, ' : '') . '$teams: [ID!]!, $after: String!) {' . $part($kind, 'first: ' . self::TICKETS_PER_PAGE . ', after: $after') . ' }',
                    [...$variables, 'after' => (string) ($pageInfo['endCursor'] ?? '')],
                    self::LIST_TIMEOUT_SECONDS,
                ) : null;
                $morePages++;

                // The tickets that did arrive are worth more than none, and the list says that it is not complete.
                if ($page === null) {
                    $list['cutOff'][] = $kind;

                    break;
                }

                $nodes = [...$nodes, ...(data_get($page, "data.{$kind}.nodes") ?? [])];
                $pageInfo = data_get($page, "data.{$kind}.pageInfo");
            }

            foreach ($nodes as $node) {
                // A ticket that changes between two pages can be on both.
                $tickets[(string) $node['id']] ??= [
                    'id' => (string) $node['id'],
                    'identifier' => (string) $node['identifier'],
                    'title' => (string) $node['title'],
                    'url' => (string) $node['url'],
                    'priority' => (int) ($node['priority'] ?? 0),
                    'estimate' => $node['estimate'] ?? null,
                    'teamKey' => (string) $node['team']['key'],
                    'stateName' => (string) $node['state']['name'],
                    'stateType' => (string) $node['state']['type'],
                    'stateColor' => self::color($node['state']['color'] ?? null),
                    'statePosition' => (float) ($node['state']['position'] ?? 0),
                    'stateProgress' => self::progress((string) $node['state']['type'], array_search($node['state']['name'], $startedStates[$node['team']['key']] ?? [], true), count($startedStates[$node['team']['key']] ?? [])),
                    'createdAt' => (string) ($node['createdAt'] ?? ''),
                    'updatedAt' => (string) ($node['updatedAt'] ?? ''),
                    'parentIdentifier' => $node['parent']['identifier'] ?? null,
                    'labels' => array_values(array_map(fn (array $tag): array => ['name' => (string) $tag['name'], 'color' => self::color($tag['color'] ?? null)], $node['labels']['nodes'] ?? [])),
                    'pullRequests' => self::pullRequests($node['attachments']['nodes'] ?? []),
                    'cycleSpan' => ($node['cycle'] ?? null) === null || ! isset($node['cycle']['number']) ? null : ['label' => $label($node['cycle']), 'startsAt' => (string) $node['cycle']['startsAt'], 'endsAt' => (string) $node['cycle']['endsAt']],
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

        $list['tickets'] = array_values($tickets);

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
        $related = self::RELATED_FIELDS;
        $json = $this->post(
            "query(\$id: String!) { issue(id: \$id) { {$related} description priority estimate labels { nodes { name color } } assignee { name email } parent { {$related} children(first: 50) { nodes { state { type } } } } children(first: 50) { nodes { {$related} } } relations(first: 20) { nodes { type relatedIssue { {$related} } } } inverseRelations(first: 20) { nodes { type issue { {$related} } } } comments(first: 50) { nodes { body createdAt user { name } botActor { name } } } } }",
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

        $siblings = array_column($issue['parent']['children']['nodes'] ?? [], 'state');
        $relations = [];

        foreach ($issue['relations']['nodes'] ?? [] as $relation) {
            $relations[] = ['kind' => $relation['type'] === 'blocks' ? 'blocking' : 'related', 'ticket' => self::relatedTicket($relation['relatedIssue'])];
        }

        foreach ($issue['inverseRelations']['nodes'] ?? [] as $relation) {
            $relations[] = ['kind' => $relation['type'] === 'blocks' ? 'blockedBy' : 'related', 'ticket' => self::relatedTicket($relation['issue'])];
        }

        return [
            'identifier' => (string) $issue['identifier'],
            'title' => (string) $issue['title'],
            'url' => (string) $issue['url'],
            'description' => (string) ($issue['description'] ?? ''),
            'assigneeName' => $issue['assignee']['name'] ?? null,
            'assigneeEmail' => $issue['assignee']['email'] ?? null,
            'ticket' => [
                ...self::relatedTicket($issue),
                'priority' => (int) ($issue['priority'] ?? 0),
                'estimate' => $issue['estimate'] ?? null,
                'labels' => array_values(array_map(fn (array $label): array => ['name' => (string) $label['name'], 'color' => self::color($label['color'] ?? null)], $issue['labels']['nodes'] ?? [])),
            ],
            'parent' => ($issue['parent'] ?? null) === null ? null : [
                ...self::relatedTicket($issue['parent']),
                'childCount' => count($siblings),
                'doneCount' => count(array_filter($siblings, fn (array $state): bool => $state['type'] === 'completed')),
            ],
            'children' => array_values(array_map(self::relatedTicket(...), $issue['children']['nodes'] ?? [])),
            'relations' => $relations,
            'mentions' => $this->mentionedTickets(implode("\n", [(string) ($issue['description'] ?? ''), ...array_column($comments, 'body')])),
            'comments' => $comments,
        ];
    }

    /**
     * The tickets a text links to. Without an answer from Linear the links stay plain, which is no reason to fail the ticket.
     *
     * @return list<RelatedTicket>
     */
    private function mentionedTickets(string $text): array
    {
        preg_match_all('#https://linear\.app/[^/\s]+/issue/([A-Z][A-Z0-9]*)-(\d{1,9})#', $text, $links, PREG_SET_ORDER);
        $wanted = array_slice(array_values(array_unique(array_map(fn (array $link): string => "{$link[1]}-{$link[2]}", $links))), 0, self::MAX_MENTIONS);

        if ($wanted === []) {
            return [];
        }

        $nodes = $this->request(
            'query($filter: IssueFilter!) { issues(first: ' . self::MAX_MENTIONS . ', filter: $filter) { nodes { ' . self::RELATED_FIELDS . ' } } }',
            ['filter' => ['or' => array_map(fn (string $identifier): array => ['team' => ['key' => ['eq' => Str::beforeLast($identifier, '-')]], 'number' => ['eq' => (int) Str::afterLast($identifier, '-')]], $wanted)]],
            'data.issues.nodes',
        );

        return is_array($nodes) ? array_values(array_map(self::relatedTicket(...), $nodes)) : [];
    }

    /**
     * @param  array<string, mixed>  $node
     * @return RelatedTicket
     */
    private static function relatedTicket(array $node): array
    {
        return [
            'identifier' => (string) $node['identifier'],
            'title' => (string) $node['title'],
            'url' => (string) $node['url'],
            'teamKey' => (string) ($node['team']['key'] ?? ''),
            // A team that Linear says nothing about counts as private.
            'isTeamPrivate' => ($node['team']['visibility'] ?? null) !== 'public',
            'stateName' => (string) $node['state']['name'],
            'stateColor' => self::color($node['state']['color'] ?? null),
            'stateType' => (string) $node['state']['type'],
            'stateProgress' => self::progress((string) $node['state']['type'], false, 0),
        ];
    }

    /**
     * How full the ring of a state is, from 0 to 1. A team orders the states of its running work, so the later ones are fuller.
     */
    private static function progress(string $type, int|string|false $place, int $count): float
    {
        return match (true) {
            $type === 'completed' => 1.0,
            $type !== 'started' => 0.0,
            is_int($place) => round(($place + 1) / ($count + 1), 2),
            default => 0.5,
        };
    }

    /** A colour goes into the style of an element, so nothing but a hex colour gets through. */
    private static function color(mixed $color): string
    {
        return is_string($color) && preg_match('/^#[0-9a-f]{3,8}$/i', $color) === 1 ? $color : '#95a2b3';
    }

    /**
     * @param  array<int, array<string, mixed>>  $attachments
     * @return list<array{number: int, title: string, url: string, state: 'open'|'draft'|'merged'|'closed'|null}>
     */
    private static function pullRequests(array $attachments): array
    {
        $found = [];

        foreach ($attachments as $attachment) {
            $url = (string) ($attachment['url'] ?? '');

            if (preg_match('#^https://[^\s"]+/pull/(\d+)#', $url, $match) !== 1) {
                continue;
            }

            $status = strtolower((string) ($attachment['metadata']['status'] ?? ''));
            $found[$match[0]] = [
                'number' => (int) $match[1],
                'title' => (string) ($attachment['title'] ?? ''),
                'url' => $match[0],
                'state' => match (true) {
                    in_array($status, ['merged', 'closed', 'draft'], true) => $status,
                    ($attachment['metadata']['draft'] ?? false) === true => 'draft',
                    // Anything else it says, such as in review or approved, is a kind of open. Without a status the state is not known.
                    $status !== '' => 'open',
                    default => null,
                },
            ];
        }

        return array_values($found);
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
     * The Linear project a ticket is in now, and the email address of who put it there or took it out; null when Linear
     * has no such ticket. Nobody is named when an integration moved it or the change is long ago.
     *
     * @return array{project: ?LinearProjectSnapshot, movedByEmail: ?string}|null
     *
     * @throws RuntimeException
     */
    public function projectOfIssueOrFail(string $issueId): ?array
    {
        $json = $this->post(
            'query($id: String!) { issue(id: $id) { id project { ' . self::PROJECT_FIELDS . ' } history(first: 50) { nodes { createdAt fromProjectId toProjectId actor { email } } } } }',
            ['id' => $issueId],
            self::LIST_TIMEOUT_SECONDS,
        );

        if ($json === null && ! $this->lastErrorWasEntityNotFound) {
            throw new RuntimeException('Linear could not be reached.');
        }

        $issue = data_get($json, 'data.issue');

        if (! is_array($issue)) {
            return null;
        }

        $projectId = $issue['project']['id'] ?? null;
        $moves = array_filter($issue['history']['nodes'] ?? [], fn (array $change): bool => ($change['fromProjectId'] ?? null) !== null || ($change['toProjectId'] ?? null) !== null);
        usort($moves, fn (array $first, array $second): int => $second['createdAt'] <=> $first['createdAt']);
        $latest = $moves[0] ?? null;

        return [
            'project' => is_array($issue['project'] ?? null) ? LinearProjectSnapshot::fromGraphql($issue['project']) : null,
            'movedByEmail' => $latest !== null && ($latest['toProjectId'] ?? null) === $projectId ? $latest['actor']['email'] ?? null : null,
        ];
    }

    /**
     * The Linear project of each ticket, for up to 100 tickets at once. A ticket that Linear does not have is left out.
     *
     * @param  list<string>  $issueIds
     * @return array<string, ?LinearProjectSnapshot> by ticket id
     *
     * @throws RuntimeException
     */
    public function projectsOfIssuesOrFail(array $issueIds): array
    {
        $nodes = data_get($this->post(
            'query($ids: [ID!]!) { issues(first: 100, includeArchived: true, filter: { id: { in: $ids } }) { nodes { id project { ' . self::PROJECT_FIELDS . ' } } } }',
            ['ids' => $issueIds],
            self::LIST_TIMEOUT_SECONDS,
        ), 'data.issues.nodes');

        if (! is_array($nodes)) {
            throw new RuntimeException('Linear could not be reached.');
        }

        return collect($nodes)->mapWithKeys(fn (array $node): array => [(string) $node['id'] => is_array($node['project'] ?? null) ? LinearProjectSnapshot::fromGraphql($node['project']) : null])->all();
    }

    /**
     * These projects, or without ids every project that is not over.
     *
     * @param  list<string>|null  $ids
     * @return list<LinearProjectSnapshot>
     *
     * @throws RuntimeException
     */
    public function projectsOrFail(?array $ids = null): array
    {
        $found = [];
        $after = null;

        // shortcut: at most 1,000 projects, far more than a workspace has open; search in Linear when one has more.
        for ($page = 0; $page < 10; $page++) {
            $connection = data_get($this->post(
                'query($filter: ProjectFilter!, $after: String) { projects(first: 100, after: $after, filter: $filter) { pageInfo { hasNextPage endCursor } nodes { ' . self::PROJECT_FIELDS . ' } } }',
                ['filter' => $ids === null ? ['status' => ['type' => ['nin' => ['completed', 'canceled']]]] : ['id' => ['in' => $ids]], 'after' => $after],
                self::LIST_TIMEOUT_SECONDS,
            ), 'data.projects');

            if (! is_array($connection)) {
                throw new RuntimeException('Linear could not be reached.');
            }

            $found = [...$found, ...array_map(LinearProjectSnapshot::fromGraphql(...), $connection['nodes'] ?? [])];
            $after = $connection['pageInfo']['endCursor'] ?? null;

            if (($connection['pageInfo']['hasNextPage'] ?? false) !== true || $after === null) {
                break;
            }
        }

        return array_values($found);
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

    /**
     * Takes a pull request off a ticket. True also when Linear does not have it there any more.
     */
    public function detachPullRequest(string $url, string $issueId): bool
    {
        $attachments = $this->request('query($url: String!) { attachmentsForURL(url: $url) { nodes { id issue { id } } } }', ['url' => $url], 'data.attachmentsForURL.nodes');

        return is_array($attachments) && collect($attachments)
            ->filter(fn (array $attachment): bool => data_get($attachment, 'issue.id') === $issueId)
            ->every(fn (array $attachment): bool => $this->removeAttachment($attachment['id']));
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
