<?php

use App\Channels\Linear\IssueFetcher;
use App\Channels\Linear\LinearIssueClient;
use App\Channels\Linear\NotificationDriver;
use App\Channels\Linear\WorkflowStateResolver;
use App\Models\LinearOauthConnection;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

function linearticketsClientNode(array $overrides = []): array
{
    return ['id' => 'issue-uuid-001', 'identifier' => 'ENG-42', 'title' => 'Fix the thing', 'url' => 'https://linear.app/acme/issue/ENG-42/fix-the-thing', 'team' => ['id' => 'team-1'], 'state' => ['name' => 'In Progress', 'type' => 'started'], 'assignee' => ['name' => 'Ada', 'email' => 'ada@example.com'], ...$overrides];
}

it('finds a ticket by identifier, link and uuid', function (): void {
    LinearOauthConnection::factory()->create();
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => ['issue' => linearticketsClientNode()]])]);
    $client = app(LinearIssueClient::class);

    foreach ([
        'ENG-42' => 'ENG-42',
        'eng-42' => 'ENG-42',
        'https://linear.app/acme/issue/ENG-42/fix-the-thing' => 'ENG-42',
        '3f2b8c1e-5d4a-4b7e-9a10-0c2d3e4f5a6b' => '3f2b8c1e-5d4a-4b7e-9a10-0c2d3e4f5a6b',
    ] as $reference => $expectedId) {
        $snapshot = $client->find($reference);

        expect($client->isReference($reference))->toBeTrue()
            ->and($snapshot->identifier)->toBe('ENG-42')
            ->and($snapshot->stateType)->toBe('started')
            ->and($snapshot->assigneeEmail)->toBe('ada@example.com')
            ->and(Http::recorded()->last()[0]['variables']['id'])->toBe($expectedId);
    }
});

it('tells a ticket that is gone from a request that failed, and asks nothing for junk', function (): void {
    LinearOauthConnection::factory()->create();
    Http::fake(['api.linear.app/graphql' => Http::sequence()
        ->push(['data' => null, 'errors' => [['message' => 'Entity not found: Issue - Could not find referenced Issue.']]])
        ->push(['data' => null, 'errors' => [['message' => 'Rate limited']]])
        ->push('', 500)
        ->push(['data' => null, 'errors' => [['message' => 'Rate limited']]]),
    ]);
    $client = app(LinearIssueClient::class);

    expect($client->find('not a ticket'))->toBeNull();
    Http::assertNothingSent();

    expect($client->lookup('ENG-1')->outcome)->toBe('gone')
        ->and($client->lookup('ENG-1')->outcome)->toBe('failed')
        ->and($client->lookup('ENG-1')->outcome)->toBe('failed')
        ->and($client->find('ENG-1'))->toBeNull();
});

it('searches tickets and opens a session on one', function (): void {
    LinearOauthConnection::factory()->create();
    Http::fake(['api.linear.app/graphql' => Http::sequence()
        ->push(['data' => ['searchIssues' => ['nodes' => [linearticketsClientNode(), linearticketsClientNode(['id' => 'issue-uuid-002', 'identifier' => 'ENG-43', 'assignee' => null])]]]])
        ->push(['data' => ['agentSessionCreateOnIssue' => ['success' => true, 'agentSession' => ['id' => 'session-1']]]]),
    ]);
    $client = app(LinearIssueClient::class);

    $results = $client->search('thing', 5);

    expect($results)->toHaveCount(2)
        ->and($results[1]->identifier)->toBe('ENG-43')
        ->and($results[1]->assigneeEmail)->toBeNull()
        ->and($client->openAgentSession('issue-uuid-001'))->toBe('session-1');
    Http::assertSent(fn (Request $request): bool => $request['variables'] === ['term' => 'thing', 'first' => 5]);
});

it('adds and removes a thread link, sets the state and assigns by email without regard to case', function (): void {
    LinearOauthConnection::factory()->create();
    Http::fake(['api.linear.app/graphql' => Http::sequence()
        ->push(['data' => ['attachmentCreate' => ['success' => true, 'attachment' => ['id' => 'attachment-1']]]])
        ->push(['data' => ['attachmentDelete' => ['success' => true]]])
        ->push(['data' => ['issueUpdate' => ['success' => true]]])
        ->push(['data' => ['users' => ['nodes' => [['id' => 'user-1']]]]])
        ->push(['data' => ['issueUpdate' => ['success' => true]]])
        ->push(['data' => ['users' => ['nodes' => []]]]),
    ]);
    $client = app(LinearIssueClient::class);

    expect($client->addThreadAttachment('issue-uuid-001', 'Yak thread', 'https://yak.test/t/1'))->toBe('attachment-1')
        ->and($client->removeAttachment('attachment-1'))->toBeTrue()
        ->and($client->setState('issue-uuid-001', 'state-done'))->toBeTrue()
        ->and($client->setAssignee('issue-uuid-001', 'Ada@Example.com'))->toBeTrue()
        // Nobody in Linear has that address, so nothing is assigned.
        ->and($client->setAssignee('issue-uuid-001', 'nobody@example.com'))->toBeFalse();
    Http::assertSent(fn (Request $request): bool => ($request['variables']['email'] ?? null) === 'Ada@Example.com' && str_contains($request['query'], 'eqIgnoreCase'));
    Http::assertSent(fn (Request $request): bool => ($request['variables']['assigneeId'] ?? null) === 'user-1');
    Http::assertSentCount(6);
});

it('takes a pull request off one ticket and leaves it on the others', function (): void {
    LinearOauthConnection::factory()->create();
    $url = 'https://github.com/acme/api/pull/7';
    Http::fake(['api.linear.app/graphql' => Http::sequence()
        ->push(['data' => ['attachmentsForURL' => ['nodes' => [['id' => 'attachment-1', 'issue' => ['id' => 'issue-1']], ['id' => 'attachment-2', 'issue' => ['id' => 'issue-2']]]]]])
        ->push(['data' => ['attachmentDelete' => ['success' => true]]])
        ->push(['data' => ['attachmentsForURL' => ['nodes' => []]]])
        ->push(['errors' => [['message' => 'Down']]]),
    ]);
    $client = app(LinearIssueClient::class);

    expect($client->detachPullRequest($url, 'issue-1'))->toBeTrue();
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => $request['variables'] === ['id' => 'attachment-1']);
    // Already gone counts as done, no answer does not.
    expect($client->detachPullRequest($url, 'issue-1'))->toBeTrue()
        ->and($client->detachPullRequest($url, 'issue-1'))->toBeFalse();
});

it('returns false when Linear refuses, cannot be reached or is not connected', function (): void {
    LinearOauthConnection::factory()->create();
    Http::fake(['api.linear.app/graphql' => Http::sequence()
        ->push(['data' => ['issueUpdate' => ['success' => false]]])
        ->push([], 500)
        ->push(['errors' => [['message' => 'Forbidden']]])
        ->pushFailedConnection()->pushFailedConnection()->pushFailedConnection(),
    ]);
    $client = app(LinearIssueClient::class);

    expect($client->setState('issue-uuid-001', 'state-done'))->toBeFalse()
        ->and($client->setState('issue-uuid-001', 'state-done'))->toBeFalse()
        ->and($client->removeAttachment('attachment-1'))->toBeFalse()
        ->and($client->find('ENG-1'))->toBeNull()
        ->and($client->search('x'))->toBe([])
        ->and($client->openAgentSession('issue-uuid-001'))->toBeNull();

    LinearOauthConnection::query()->delete();
    $sent = Http::recorded()->count();

    expect($client->setState('issue-uuid-001', 'state-done'))->toBeFalse();
    Http::assertSentCount($sent);
});

it('takes the leftmost completed state of the ticket team as done', function (): void {
    LinearOauthConnection::factory()->create();
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => ['issue' => ['team' => ['states' => ['nodes' => [
        ['id' => 'state-progress', 'name' => 'In Progress', 'type' => 'started', 'position' => 2],
        ['id' => 'state-canceled', 'name' => 'Canceled', 'type' => 'canceled', 'position' => 6],
        ['id' => 'state-shipped', 'name' => 'Shipped', 'type' => 'completed', 'position' => 5],
        ['id' => 'state-done', 'name' => 'Done', 'type' => 'completed', 'position' => 4],
    ]]]]]])]);

    expect(app(WorkflowStateResolver::class)->doneForIssue('issue-uuid-001'))->toBe('state-done');
});

it('logs a failed token refresh where each caller reports it', function (string $class, ?string $channel, string $message, string $contextKey): void {
    LinearOauthConnection::factory()->create(['refresh_token' => null, 'expires_at' => now()->subMinute()]);
    Log::shouldReceive($channel === null ? 'driver' : 'channel')->withArgs($channel === null ? [] : [$channel])->once()->andReturnSelf();
    Log::shouldReceive('warning')->once()->with($message, Mockery::on(fn (array $context): bool => array_keys($context) === [$contextKey]));

    $class === NotificationDriver::class
        ? app(NotificationDriver::class)->postAgentActivity('session-1', 'thought', 'hello')
        : app(IssueFetcher::class)->labelNames('ENG-1');
})->with([
    'notification driver' => [NotificationDriver::class, null, 'LinearNotificationDriver skipped: refresh failed', 'message'],
    'issue fetcher' => [IssueFetcher::class, 'yak', 'LinearIssueFetcher: OAuth refresh failed', 'error'],
]);
