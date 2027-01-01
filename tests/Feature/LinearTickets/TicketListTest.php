<?php

use App\Enums\ThreadVisibility;
use App\Jobs\RefreshRemoteReadJob;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/FakeLinear.php';

function linearticketsLink(Thread $thread, string $identifier, array $attributes = []): ThreadLinearIssue
{
    return ThreadLinearIssue::factory()->create(['thread_id' => $thread->id, 'linear_issue_id' => "id-{$identifier}", 'identifier' => $identifier, ...$attributes]);
}

it('puts the tickets on both start screens without asking Linear in the request, only for a person who has a list', function (string $route): void {
    config()->set('yak.channels.linear.oauth_client_id', 'cid-test');
    linearticketsJane();
    Queue::fake();

    $this->get(route($route))->assertOk()->assertInertia(fn ($page) => $page->missing('nav.hasLinearTickets'));
    linearConnection();

    $this->get(route($route))->assertOk()->assertInertia(fn ($page) => $page->where('nav.hasLinearTickets', true)->where('linearTickets.connection', 'connected')->where('linearTickets.fetched.state', 'loading'));
    Queue::assertPushed(RefreshRemoteReadJob::class, fn (RefreshRemoteReadJob $job): bool => str_starts_with($job->key, 'linear-tickets-3:'));
})->with(['home', 'threads.new']);

it('says how Linear is connected, and nothing to a person who cannot connect it', function (): void {
    config()->set('yak.channels.linear.oauth_client_id', 'cid-test');
    $this->getJson(route('threads.linear-tickets'))->assertUnauthorized();
    $jane = linearticketsJane();

    $this->getJson(route('threads.linear-tickets'))->assertNotFound();

    $jane->forceFill(['is_admin' => true])->save();
    $this->getJson(route('threads.linear-tickets'))->assertJsonPath('connection', 'none');

    linearConnection()->markDisconnected();
    $this->getJson(route('threads.linear-tickets'))->assertJsonPath('connection', 'expired')->assertJsonPath('canConnect', true);

    $jane->forceFill(['is_admin' => false])->save();
    $this->getJson(route('threads.linear-tickets'))->assertJsonPath('connection', 'expired')->assertJsonPath('canConnect', false);
});

it('lists own, finished and unassigned tickets the way Linear shows them', function (): void {
    $jane = linearticketsJane();
    linearConnection();
    $pull = fn (int $number, array $metadata): array => ['title' => "Pull {$number}", 'url' => "https://github.com/acme/app/pull/{$number}", 'metadata' => $metadata];
    linearticketsFake(['tickets' => [
        'mine' => [
            linearticketsNode('ENG-1', [
                'state' => ['name' => 'In Progress', 'type' => 'started', 'color' => '#0f783c', 'position' => 1],
                'labels' => ['nodes' => [['name' => 'Bug', 'color' => '#eb5757'], ['name' => 'Odd', 'color' => 'red;background:url(x)']]],
                'attachments' => ['nodes' => [$pull(1, ['status' => 'merged']), $pull(2, ['status' => 'inReview']), $pull(3, ['status' => 'open', 'draft' => true]), $pull(4, []), $pull(1, ['status' => 'merged']), ['title' => 'No pull request', 'url' => 'javascript:alert(1)/pull/9', 'metadata' => []]]],
                'parent' => ['identifier' => 'ENG-9'],
                'cycle' => ['isActive' => true, 'isNext' => false, 'name' => null, 'number' => 7, 'startsAt' => '2026-03-01', 'endsAt' => '2026-03-08'],
            ]),
            linearticketsNode('ENG-2', ['cycle' => ['isActive' => false, 'isNext' => true]]),
        ],
        'done' => [linearticketsNode('ENG-3', ['state' => ['name' => 'Done', 'type' => 'completed']])],
        'free' => [linearticketsNode('ENG-4')],
        'rest' => [linearticketsNode('SEC-5', ['cycle' => null, 'team' => ['key' => 'SEC']])],
    ]]);

    $data = linearticketsList($jane);

    expect(array_map(fn (array $ticket): array => [$ticket['identifier'], $ticket['cycle'], $ticket['isMine'], $ticket['isTeamPrivate']], $data['tickets']))
        ->toBe([['ENG-1', 'active', true, false], ['ENG-2', 'next', true, false], ['ENG-3', 'active', true, false], ['ENG-4', 'active', false, false], ['SEC-5', null, false, true]])
        ->and($data['teams'][0])->toMatchArray(['key' => 'ENG', 'hasCycles' => true, 'active' => ['label' => 'Cycle 7', 'endsAt' => '2026-03-08T00:00:00Z'], 'next' => null])
        ->and($data['person'])->toBe('Jane Cooper')
        // In Progress is the first of the three started states of the team.
        ->and($data['tickets'][0])->toMatchArray(['stateColor' => '#0f783c', 'stateProgress' => 0.25, 'parentIdentifier' => 'ENG-9', 'cycleSpan' => ['label' => 'Cycle 7', 'startsAt' => '2026-03-01', 'endsAt' => '2026-03-08'], 'labels' => [['name' => 'Bug', 'color' => '#eb5757'], ['name' => 'Odd', 'color' => '#95a2b3']]])
        ->and(array_column($data['tickets'][0]['pullRequests'], 'state', 'number'))->toBe([1 => 'merged', 2 => 'open', 3 => 'draft', 4 => null]);
    // Unassigned tickets of a past or a later cycle come with the ones that have no cycle.
    Http::assertSent(fn (Request $request): bool => str_contains($request['query'], 'or: [{ cycle: { null: true } }, { cycle: { isActive: { eq: false }, isNext: { eq: false } } }]'));
});

it('reads a long backlog page by page', function (): void {
    $jane = linearticketsJane();
    linearConnection();
    linearticketsFake(['tickets' => ['rest' => [linearticketsNode('ENG-1')]], 'cursor' => 'page-2', 'pages' => ['page-2' => [['ENG-1', 'ENG-2'], 'page-3'], 'page-3' => [['ENG-3'], null]]]);

    $list = linearticketsList($jane);

    // ENG-1 changed between the two pages, so Linear gave it twice.
    expect(array_column($list['tickets'], 'identifier'))->toBe(['ENG-1', 'ENG-2', 'ENG-3'])
        ->and($list['cutOff'])->toBe([]);
    Http::assertSent(fn (Request $request): bool => ($request['variables']['after'] ?? null) === 'page-2' && ! str_contains($request['query'], '$user'));
});

it('keeps what it has and says which part is missing', function (array $pages, int $requests): void {
    $jane = linearticketsJane();
    linearConnection();
    linearticketsFake(['tickets' => ['rest' => [linearticketsNode('ENG-1')]], 'cursor' => 'page-2', 'pages' => $pages]);

    $list = linearticketsList($jane);

    expect(array_column($list['tickets'], 'identifier'))->toBe(['ENG-1', 'ENG-2'])
        ->and($list['cutOff'])->toBe(['rest']);
    Http::assertSentCount($requests);
})->with([
    'a later page fails' => [['page-2' => [['ENG-2'], 'page-3']], 4],
    'a backlog without an end' => [['page-2' => [['ENG-2'], 'page-2']], 8],
]);

it('keeps the last list and its time when Linear fails, and asks again at once after a retry', function (): void {
    $jane = linearticketsJane();
    linearConnection();
    // This link is older than the list, so it does not say that the ticket is now of this person.
    linearticketsLink(Thread::factory()->create(['owner_user_id' => $jane->id]), 'ENG-1', ['assignee_email' => 'jane@example.com']);
    $this->travel(1)->minutes();
    $linear = linearticketsFake(['tickets' => ['free' => [linearticketsNode('ENG-1')]]]);
    $this->getJson(route('threads.linear-tickets'))->assertJsonPath('fetched.state', 'loading');
    $listedAt = $this->getJson(route('threads.linear-tickets'))->json('fetched.updatedAt');

    $this->travel(3)->minutes();
    $linear->isDown = true;
    $this->getJson(route('threads.linear-tickets'));

    foreach ([['retry' => 1], []] as $query) {
        $this->getJson(route('threads.linear-tickets', $query))->assertJsonPath('fetched.updatedAt', $listedAt)->assertJsonPath('fetched.data.tickets.0.isMine', false);
    }
    $this->getJson(route('threads.linear-tickets'))->assertJsonPath('fetched.state', 'unreachable')->assertJsonPath('fetched.data.tickets.0.identifier', 'ENG-1');

    $linear->isDown = false;
    $linear->tickets = ['mine' => [linearticketsNode('ENG-9')]];
    $this->getJson(route('threads.linear-tickets', ['retry' => 1]));
    $this->getJson(route('threads.linear-tickets'))->assertJsonPath('fetched.data.tickets.0.identifier', 'ENG-9');
});

it('takes the assignee of a thread link when it is newer than the list', function (): void {
    $jane = linearticketsJane();
    linearConnection();
    $link = linearticketsLink(Thread::factory()->closed()->create(['owner_user_id' => $jane->id]), 'ENG-1', ['assignee_email' => 'jane@example.com']);
    $this->travel(1)->minutes();
    linearticketsFake(['tickets' => ['free' => [linearticketsNode('ENG-1')]]]);
    expect(linearticketsList($jane)['tickets'][0]['isMine'])->toBeFalse();

    $this->travel(1)->minutes();
    $link->touch();

    expect(linearticketsList($jane)['tickets'][0]['isMine'])->toBeTrue();
});

it('shows the open thread of a ticket, the closed one only for a finished ticket, and no private thread of somebody else', function (): void {
    $jane = linearticketsJane();
    linearConnection();
    $other = User::factory()->create(['name' => 'Priya Shah']);
    linearticketsLink(Thread::factory()->create(['owner_user_id' => $other->id]), 'ENG-1');
    linearticketsLink($own = Thread::factory()->create(['owner_user_id' => $jane->id, 'last_activity_at' => now()->subDay()]), 'ENG-1');
    linearticketsLink($shared = Thread::factory()->create(['owner_user_id' => $other->id]), 'ENG-2');
    linearticketsLink(Thread::factory()->closed()->create(['owner_user_id' => $jane->id]), 'ENG-3');
    linearticketsLink($finished = Thread::factory()->closed()->create(['owner_user_id' => $jane->id]), 'ENG-4');
    linearticketsLink(Thread::factory()->create(['owner_user_id' => $other->id, 'visibility' => ThreadVisibility::Private]), 'ENG-5');
    linearticketsFake(['tickets' => ['mine' => [linearticketsNode('ENG-1'), linearticketsNode('ENG-2'), linearticketsNode('ENG-3')], 'done' => [linearticketsNode('ENG-4', ['state' => ['name' => 'Done', 'type' => 'completed']])], 'free' => [linearticketsNode('ENG-5')]]]);

    $threads = array_column(linearticketsList($jane)['tickets'], 'thread', 'identifier');

    expect($threads['ENG-1'])->toMatchArray(['id' => $own->public_id, 'ownerName' => null])
        ->and($threads['ENG-1']['state'])->not->toBe('closed')
        ->and($threads['ENG-2'])->toMatchArray(['id' => $shared->public_id, 'ownerName' => 'Priya Shah'])
        ->and($threads['ENG-3'])->toBeNull()
        ->and($threads['ENG-4'])->toMatchArray(['id' => $finished->public_id, 'state' => 'closed'])
        ->and($threads['ENG-5'])->toBeNull();
});

it('suggests the repository of the last ticket of a team that the person started, never of somebody else', function (): void {
    $jane = linearticketsJane();
    linearConnection();
    foreach (['acme/old' => 'ENG-1', 'acme/app' => 'ENG-2', 'acme/site' => 'WEB-1'] as $repo => $identifier) {
        linearticketsLink(Thread::factory()->create(['repo' => $repo]), $identifier, ['linked_by_user_id' => $jane->id]);
    }
    // What other people work in stays theirs, also when it is newer.
    $other = User::factory()->create();
    foreach (['WEB-2', 'OPS-1'] as $identifier) {
        linearticketsLink(Thread::factory()->create(['repo' => 'acme/hidden']), $identifier, ['linked_by_user_id' => $other->id]);
    }
    linearticketsFake();

    expect((array) linearticketsList($jane)['repositoryByTeam'])->toBe(['WEB' => 'acme/site', 'ENG' => 'acme/app']);
});

it('remembers who a person is in Linear, and leaves out private teams then', function (): void {
    $jane = linearticketsJane();
    linearConnection();
    linearticketsFake(['people' => [['name' => 'Jane Cooper', 'email' => 'jane@old.example']]]);
    expect(linearticketsList($jane)['person'])->toBeNull();

    $this->put(route('threads.linear-people.pick'), ['email' => 'jane@old.example'])->assertSessionHasErrors('email');
    $this->getJson(route('threads.linear-people'))->assertJsonPath('data.0.name', 'Jane Cooper');
    $this->put(route('threads.linear-people.pick'), ['email' => 'nobody@example.com'])->assertSessionHasErrors('email');
    $this->put(route('threads.linear-people.pick'), ['email' => 'jane@old.example'])->assertSessionHasNoErrors();

    $data = linearticketsList($jane->refresh());
    $this->getJson(route('threads.linear-tickets'))->assertJsonPath('isPersonPicked', true);
    expect($data['person'])->toBe('Jane Cooper')
        ->and(array_column($data['teams'], 'key'))->toBe(['ENG']);
    Http::assertSent(fn (Request $request): bool => ($request['variables']['teams'] ?? null) === ['team-ENG']);
});

it('leaves out private teams while the sign-in address is not verified', function (): void {
    $jane = linearticketsJane();
    linearConnection();
    linearticketsFake();
    expect(array_column(linearticketsList($jane)['teams'], 'key'))->toBe(['ENG', 'SEC']);

    $jane->forceFill(['email_verified_at' => null])->save();

    expect(array_column(linearticketsList($jane)['teams'], 'key'))->toBe(['ENG']);
});

it('keeps how a person arranged the tickets, one change at a time', function (): void {
    linearticketsJane();
    linearConnection();
    linearticketsFake();
    $save = fn (array $change) => $this->patchJson(route('settings.linear-ticket-list.update'), $change);

    $save(['group' => 'project', 'subgroup' => null, 'collapsed' => ['project:Billing']])->assertNoContent();
    $save(['filters' => ['labels' => ['Bug', '__none__'], 'hasThread' => true]])->assertNoContent();
    $save(['group' => 'mood'])->assertUnprocessable();
    $save(['filters' => ['mood' => ['good']]])->assertUnprocessable();

    $this->getJson(route('threads.linear-tickets'))->assertJsonPath('arrangement', ['group' => 'project', 'subgroup' => null, 'collapsed' => ['project:Billing'], 'filters' => ['labels' => ['Bug', '__none__'], 'hasThread' => true]]);
});
