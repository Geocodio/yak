<?php

use App\DataTransferObjects\LinearIssueSnapshot;
use App\Enums\ConnectionAccess;
use App\Models\Connection;
use App\Models\User;
use App\Services\Linear\LinearTickets;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/FakeLinear.php';

function linearticketsHtml(string $markdown, bool $hasLines): string
{
    return (new ReflectionMethod(LinearTickets::class, 'html'))->invoke(null, 'ENG-1', $markdown, [], $hasLines);
}

function linearticketsImageUrl(string $upload = 'https://uploads.linear.app/a/b'): string
{
    return route('threads.linear-tickets.image', ['ENG-1', substr(sha1($upload), 0, 20)]);
}

it('shows the text of a ticket on the list only, without scripts or upload addresses', function (): void {
    $jane = linearticketsJane();
    linearConnection();
    linearticketsFake(['tickets' => ['free' => [linearticketsNode('ENG-1')]], 'issue' => linearticketsIssue([
        'description' => "**Broken** <script>alert(1)</script>\n\n![shot](https://uploads.linear.app/a/b)",
        'assignee' => ['name' => 'Priya Shah', 'email' => 'priya@example.com'],
        'comments' => ['nodes' => [
            ['body' => 'Second', 'createdAt' => '2026-03-02T10:00:00Z', 'user' => ['name' => 'Sam Reyes'], 'botActor' => null],
            ['body' => 'First', 'createdAt' => '2026-03-01T10:00:00Z', 'user' => null, 'botActor' => ['name' => 'Robot']],
        ]],
    ])]);
    linearticketsList($jane);

    $this->getJson(route('threads.linear-tickets.show', 'ENG-1'))->assertJsonPath('state', 'loading');
    $ticket = $this->getJson(route('threads.linear-tickets.show', 'ENG-1'))->assertJsonPath('state', 'ready')->json('data');

    expect($ticket['bodyHtml'])->toContain('<strong>Broken</strong>', '<img data-linear-image="/threads/new/linear-tickets/ENG-1/images/')
        ->not->toContain('<script>')
        ->not->toContain('uploads.linear.app')
        ->not->toContain('[Image #1]')
        ->and($ticket['takenBy'])->toBe('Priya Shah')
        ->and(array_column($ticket['comments'], 'author'))->toBe(['Robot', 'Sam Reyes']);

    $this->getJson(route('threads.linear-tickets.show', 'SEC-1'))->assertNotFound();
});

it('shows callouts, linked tickets and relations, but none of a private team the person is not in', function (): void {
    $jane = linearticketsJane();
    linearConnection();
    linearticketsFake(['tickets' => ['mine' => [linearticketsNode('ENG-1')]], 'linked' => [linearticketsRelated('ENG-2'), linearticketsRelated('HR-3', 'private')], 'issue' => linearticketsIssue([
        'description' => "> [!NOTE]\n> Read this first.\n\nSee [ENG-2](https://linear.app/acme/issue/ENG-2/title) and [HR-3](https://linear.app/acme/issue/HR-3/salaries).",
        'parent' => [...linearticketsRelated('ENG-5'), 'children' => ['nodes' => [['state' => ['type' => 'completed']], ['state' => ['type' => 'started']]]]],
        'children' => ['nodes' => [linearticketsRelated('SEC-6', 'private'), linearticketsRelated('HR-7', 'private')]],
        'relations' => ['nodes' => [['type' => 'blocks', 'relatedIssue' => linearticketsRelated('ENG-8')], ['type' => 'related', 'relatedIssue' => linearticketsRelated('HR-9', 'private')]]],
        'inverseRelations' => ['nodes' => [['type' => 'blocks', 'issue' => linearticketsRelated('ENG-10')]]],
    ])]);
    linearticketsList($jane);

    $ticket = linearticketsText($jane, 'ENG-1')['data'];

    expect($ticket['bodyHtml'])->toContain('<blockquote data-callout="note"><p>Read this first.', '--state-color:#e2e2e2', '<b>ENG-2</b><span>Title of &lt;ENG-2&gt;</span></a>', '<b>HR-3</b></a>')
        ->not->toContain('Title of &lt;HR-3')
        ->and($ticket['parent'])->toMatchArray(['identifier' => 'ENG-5', 'childCount' => 2, 'doneCount' => 1])
        ->and(array_column($ticket['children'], 'identifier'))->toBe(['SEC-6'])
        ->and(array_map(fn (array $relation): array => [$relation['kind'], $relation['ticket']['identifier']], $ticket['relations']))->toBe([['blocking', 'ENG-8'], ['blockedBy', 'ENG-10']]);
});

it('shows a parent ticket of a private team only to people in that team', function (string $parent, ?string $shown): void {
    $jane = linearticketsJane();
    linearticketsPick($jane, ['parent' => [...linearticketsRelated($parent, 'private'), 'children' => ['nodes' => []]]]);

    expect(linearticketsText($jane, 'ENG-1')['data']['parent']['identifier'] ?? null)->toBe($shown);
})->with(['in the team' => ['SEC-5', 'SEC-5'], 'not in the team' => ['HR-5', null]]);

it('does not read a ticket that moved to another team by its old identifier', function (): void {
    $jane = linearticketsJane();
    linearticketsPick($jane, ['identifier' => 'SEC-9']);

    $fetched = linearticketsText($jane, 'ENG-1');

    expect($fetched['state'])->toBe('ready')
        ->and($fetched['data'])->toBeNull();
});

it('downloads an image of a listed ticket in a job, and no other image', function (): void {
    linearticketsPick(linearticketsJane(), ['description' => '![shot](https://uploads.linear.app/a/b)']);
    Http::fake(['uploads.linear.app/*' => Http::response(base64_decode(LINEARTICKETS_PNG))]);
    $url = linearticketsImageUrl();

    $this->get($url)->assertStatus(202);
    $image = $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');

    expect($image->getContent())->toBe(base64_decode(LINEARTICKETS_PNG));
    $this->get(route('threads.linear-tickets.image', ['ENG-1', str_repeat('a', 20)]))->assertNotFound();
    $this->get(route('threads.linear-tickets.image', ['SEC-1', basename($url)]))->assertNotFound();
});

it('keeps the text and the images that one person loaded from a person whose list does not have the ticket', function (): void {
    $jane = linearticketsJane();
    $linear = linearticketsPick($jane, ['description' => '![shot](https://uploads.linear.app/a/b)']);
    Http::fake(['uploads.linear.app/*' => Http::response(base64_decode(LINEARTICKETS_PNG))]);
    $this->get(linearticketsImageUrl())->assertStatus(202);
    $this->get(linearticketsImageUrl())->assertOk();

    $priya = User::factory()->create(['name' => 'Priya Shah', 'email' => 'priya@example.com']);
    $linear->tickets = [];
    $linear->people = [['name' => 'Priya Shah', 'email' => 'priya@example.com']];
    $this->actingAs($priya);
    expect(linearticketsList($priya)['tickets'])->toBe([]);

    $this->get(linearticketsImageUrl())->assertNotFound();
    $this->getJson(route('threads.linear-tickets.show', 'ENG-1'))->assertNotFound();
    expect(app(LinearTickets::class)->startingText($priya, 'ENG-1', '', 0))->toBeNull()
        ->and(app(LinearTickets::class)->startingText($jane, 'ENG-1', '', 0))->not->toBeNull();
});

it('takes a ticket away from a person who lost its team after they picked it', function (): void {
    $jane = linearticketsJane();
    linearConnection();
    $linear = linearticketsFake(['tickets' => ['free' => [linearticketsNode('SEC-1', ['team' => ['key' => 'SEC']])]], 'issue' => linearticketsIssue(['identifier' => 'SEC-1'])]);
    linearticketsList($jane);
    linearticketsText($jane, 'SEC-1');
    expect(app(LinearTickets::class)->startingText($jane, 'SEC-1', '', 0))->not->toBeNull();

    $this->travel(3)->minutes();
    $linear->tickets = [];
    $linear->teams = ['ENG' => 'public'];

    expect(linearticketsList($jane)['tickets'])->toBe([])
        ->and(app(LinearTickets::class)->startingText($jane, 'SEC-1', '', 0))->toBeNull();
});

it('lets a reviewer and a link see a ticket of a private team only when they are in it', function (string $key, bool $isInTeam): void {
    $jane = linearticketsJane();
    linearConnection();
    linearticketsFake(['issue' => linearticketsIssue([...linearticketsRelated("{$key}-3", 'private'), 'identifier' => "{$key}-3"])]);
    $issue = new LinearIssueSnapshot('issue-1', "{$key}-3", 'Rotate the keys', "https://linear.app/acme/issue/{$key}-3", teamKey: $key, isTeamPrivate: true);
    app(LinearTickets::class)->readForReview($jane, "{$key}-3");
    app(LinearTickets::class)->readForReview($jane, "{$key}-3");

    expect(app(LinearTickets::class)->readForReview($jane, "{$key}-3") !== null)->toBe($isInTeam)
        ->and(app(LinearTickets::class)->canSee($jane, $issue))->toBe($isInTeam)
        ->and(LinearTickets::isOfPublicTeam("{$key}-3"))->toBeFalse();
})->with(['in the team' => ['SEC', true], 'not in the team' => ['HR', false]]);

it('lets everybody see a public ticket only while the Linear connection is open to all', function (): void {
    $jane = linearticketsJane();
    linearConnection();
    linearticketsFake(['issue' => linearticketsIssue(linearticketsRelated('ENG-1'))]);
    app(LinearTickets::class)->readForReview($jane, 'ENG-1');

    expect(app(LinearTickets::class)->isOpenTo(null))->toBeTrue()
        ->and(LinearTickets::isOfPublicTeam('ENG-1'))->toBeTrue()
        ->and(LinearTickets::isOfPublicTeam('ENG-2'))->toBeFalse();

    Connection::factory()->linear()->create(['access' => ConnectionAccess::Chosen]);

    expect(app(LinearTickets::class)->isOpenTo($jane))->toBeFalse()
        ->and(app(LinearTickets::class)->isOpenTo(null))->toBeFalse()
        ->and(LinearTickets::isOfPublicTeam('ENG-1'))->toBeFalse();
});

it('counts the images of a ticket apart from the other requests of the start screen', function (): void {
    linearticketsPick(linearticketsJane());
    $remaining = fn (): int => (int) $this->getJson(route('threads.linear-tickets'))->headers->get('X-RateLimit-Remaining');
    $before = $remaining();

    foreach (range(1, 3) as $ignored) {
        $this->get(route('threads.linear-tickets.image', ['ENG-1', str_repeat('a', 20)]));
    }

    expect($remaining())->toBe($before - 1);
});

it('says that an image did not load, and tries again when asked', function (): void {
    linearticketsPick(linearticketsJane(), ['description' => '![clip](https://uploads.linear.app/a/clip.mp4)']);
    Http::fake(['uploads.linear.app/*' => Http::response('no image')]);
    $url = linearticketsImageUrl('https://uploads.linear.app/a/clip.mp4');

    $this->get($url)->assertStatus(202);
    $this->get($url)->assertNotFound();
    $this->get("{$url}?retry=1")->assertStatus(202);
});

it('shows a callout with its icon, with and without line numbers', function (): void {
    $cases = [
        'a known icon' => ["<!-- linear:callout icon=:scales: -->\n> [!NOTE]\n> Read this.", ['#<blockquote[^>]* data-callout="note" data-icon="⚖️">\s*<p[^>]*>Read this\.#u'], []],
        'no icon' => ["> [!WARNING]\n> One.\n>\n> Two.", ['#<blockquote[^>]* data-callout="warning">\s*<p[^>]*>One\.</p>\s*<p[^>]*>Two\.#'], ['data-icon']],
        'an unknown icon' => ["<!-- linear:callout icon=:my_secret_icon: -->\n\n> [!NOTE]\n> Read this.", ['#data-callout="note">#'], ['data-icon', 'secret']],
        'a list' => ["> [!NOTE]\n>\n> - one\n> - two", ['#<blockquote[^>]* data-callout="note">\s*<ul#'], ['<p></p>']],
        'a plain quote' => ["<!-- linear:callout icon=:scales: -->\n> Just a quote.", ['#<blockquote[^>]*>\s*<p[^>]*>Just a quote\.#'], ['data-callout', 'data-icon']],
    ];

    foreach ($cases as $case => [$markdown, $contains, $lacks]) {
        foreach ([false, true] as $hasLines) {
            $html = linearticketsHtml($markdown, $hasLines);

            foreach ($contains as $pattern) {
                expect($html)->toMatch($pattern, $case);
            }

            foreach (['[!', 'linear:callout', ...$lacks] as $text) {
                expect(str_contains($html, $text))->toBeFalse("{$case}: {$text}");
            }
        }
    }
});

it('keeps the line of every block of a callout', function (): void {
    expect(linearticketsHtml("<!-- linear:callout icon=:bulb: -->\n> [!NOTE]\n>\n> Read this.", true))->toContain('<p data-line="4">Read this.');
});
