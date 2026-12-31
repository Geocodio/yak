<?php

use App\Models\User;
use App\Services\Linear\LinearTickets;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const LINEARTICKETS_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

function linearticketsNode(string $identifier, array $overrides = []): array
{
    return ['id' => "id-{$identifier}", 'identifier' => $identifier, 'title' => "Title of {$identifier}", 'url' => "https://linear.app/acme/issue/{$identifier}", 'priority' => 2, 'estimate' => null, 'team' => ['key' => 'ENG'], 'state' => ['name' => 'Todo', 'type' => 'unstarted'], 'project' => null, 'cycle' => ['isActive' => true, 'isNext' => false], ...$overrides];
}

function linearticketsIssue(array $overrides = []): array
{
    return ['identifier' => 'ENG-1', 'title' => 'Fix the totals', 'url' => 'https://linear.app/acme/issue/ENG-1', 'description' => 'Totals are wrong.', 'assignee' => null, 'state' => ['name' => 'Todo', 'type' => 'unstarted'], 'labels' => ['nodes' => []], 'comments' => ['nodes' => []], ...$overrides];
}

/** A ticket that another one names. */
function linearticketsRelated(string $identifier, string $visibility = 'public'): array
{
    return ['identifier' => $identifier, 'title' => "Title of <{$identifier}>", 'url' => "https://linear.app/acme/issue/{$identifier}/title", 'team' => ['key' => explode('-', $identifier)[0], 'visibility' => $visibility], 'state' => ['name' => 'Todo', 'type' => 'unstarted', 'color' => '#e2e2e2']];
}

/**
 * Linear behind the ticket reads. Change a property of the answer to change what Linear says from then on.
 *
 * `tickets` is keyed by kind (mine, done, free, rest). With a `cursor`, the unassigned backlog has more pages:
 * `pages` holds `[identifiers, next cursor]` for each cursor, and any other cursor fails.
 */
function linearticketsFake(array $state = []): stdClass
{
    $linear = (object) [
        'tickets' => [], 'issue' => null, 'linked' => [], 'isDown' => false, 'cursor' => null, 'pages' => [],
        'people' => [['name' => 'Jane Cooper', 'email' => 'jane@example.com']],
        'teams' => ['ENG' => 'public', 'SEC' => 'private'],
        ...$state,
    ];

    $team = fn (string $key, string $visibility): array => ['id' => "team-{$key}", 'key' => $key, 'name' => $key, 'visibility' => $visibility, 'cyclesEnabled' => true, 'states' => ['nodes' => [['name' => 'Live', 'position' => 3], ['name' => 'In Review', 'position' => 2], ['name' => 'In Progress', 'position' => 1]]], 'activeCycle' => ['name' => null, 'number' => 7, 'endsAt' => '2026-03-08T00:00:00Z'], 'cycles' => ['nodes' => []]];

    Http::fake(['api.linear.app/graphql' => function (Request $request) use ($linear, $team) {
        if ($linear->isDown) {
            return Http::response([], 502);
        }

        $query = (string) $request['query'];
        $email = $request['variables']['email'] ?? null;
        $after = $request['variables']['after'] ?? null;
        $page = fn (array $nodes, ?string $next): array => ['pageInfo' => ['hasNextPage' => $next !== null, 'endCursor' => $next], 'nodes' => $nodes];

        if ($after !== null) {
            [$identifiers, $next] = $linear->pages[$after] ?? [null, null];

            return $identifiers === null ? Http::response([], 502) : Http::response(['data' => ['rest' => $page(array_map(linearticketsNode(...), $identifiers), $next)]]);
        }

        return Http::response(['data' => match (true) {
            str_contains($query, 'organization') => ['organization' => ['urlKey' => 'acme'], 'users' => ['nodes' => in_array($email, array_column($linear->people, 'email'), true) ? [['id' => 'person-1', 'name' => 'Jane Cooper', 'teams' => ['nodes' => array_map($team, array_keys($linear->teams), $linear->teams)]]] : []]],
            str_contains($query, 'mine:') => collect(['mine', 'done', 'free', 'rest'])->mapWithKeys(fn (string $kind): array => [$kind => $page($linear->tickets[$kind] ?? [], $kind === 'rest' ? $linear->cursor : null)])->all(),
            str_contains($query, 'users(first: 250') => ['users' => ['nodes' => $linear->people]],
            str_contains($query, '$filter: IssueFilter!') => ['issues' => ['nodes' => $linear->linked]],
            default => ['issue' => $linear->issue],
        }]);
    }]);

    return $linear;
}

function linearticketsJane(): User
{
    $jane = User::factory()->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']);
    test()->actingAs($jane);

    return $jane;
}

/** The first read only queues the job, which the sync queue runs at once. */
function linearticketsList(User $person): array
{
    app(LinearTickets::class)->read($person);

    return app(LinearTickets::class)->read($person)['fetched']['data'];
}

function linearticketsText(User $person, string $identifier): ?array
{
    app(LinearTickets::class)->readTicket($person, $identifier);

    return app(LinearTickets::class)->readTicket($person, $identifier);
}

/** Lists ENG-1 and reads its text, as the start screen does when a person picks it. */
function linearticketsPick(User $person, array $issue = []): stdClass
{
    linearConnection();
    $linear = linearticketsFake(['tickets' => ['free' => [linearticketsNode('ENG-1')]], 'issue' => linearticketsIssue($issue)]);
    linearticketsList($person);
    linearticketsText($person, 'ENG-1');

    return $linear;
}
