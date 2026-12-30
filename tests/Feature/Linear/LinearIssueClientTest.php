<?php

use App\Channels\Linear\IssueFetcher;
use App\Channels\Linear\LinearIssueClient;
use App\Channels\Linear\NotificationDriver;
use App\Channels\Linear\WorkflowStateResolver;
use App\Models\LinearOauthConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

function linearIssueNode(array $overrides = []): array
{
    return array_merge([
        'id' => 'issue-uuid-001',
        'identifier' => 'ENG-42',
        'title' => 'Fix the thing',
        'url' => 'https://linear.app/acme/issue/ENG-42/fix-the-thing',
        'team' => ['id' => 'team-1'],
        'state' => ['name' => 'In Progress', 'type' => 'started'],
        'assignee' => ['name' => 'Ada', 'email' => 'ada@example.com'],
    ], $overrides);
}

beforeEach(function () {
    LinearOauthConnection::factory()->create();
});

it('finds a ticket by identifier, link and uuid', function (string $reference, string $expectedId) {
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => ['issue' => linearIssueNode()]])]);

    $snapshot = app(LinearIssueClient::class)->find($reference);

    expect($snapshot->identifier)->toBe('ENG-42')
        ->and($snapshot->stateType)->toBe('started')
        ->and($snapshot->assigneeEmail)->toBe('ada@example.com');
    Http::assertSent(fn (Request $request): bool => $request['variables']['id'] === $expectedId);
})->with([
    'identifier' => ['ENG-42', 'ENG-42'],
    'link' => ['https://linear.app/acme/issue/ENG-42/fix-the-thing', 'ENG-42'],
    'uuid' => ['3f2b8c1e-5d4a-4b7e-9a10-0c2d3e4f5a6b', '3f2b8c1e-5d4a-4b7e-9a10-0c2d3e4f5a6b'],
]);

it('returns null for junk', function () {
    Http::fake();

    expect(app(LinearIssueClient::class)->find('not a ticket'))->toBeNull();
    Http::assertNothingSent();
});

it('returns null when the ticket is unknown or Linear reports errors', function () {
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => null, 'errors' => [['message' => 'Entity not found']]])]);

    expect(app(LinearIssueClient::class)->find('ENG-1'))->toBeNull();
});

it('searches tickets', function () {
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => ['searchIssues' => ['nodes' => [
        linearIssueNode(),
        linearIssueNode(['id' => 'issue-uuid-002', 'identifier' => 'ENG-43', 'assignee' => null]),
    ]]]])]);

    $results = app(LinearIssueClient::class)->search('thing', 5);

    expect($results)->toHaveCount(2)
        ->and($results[1]->identifier)->toBe('ENG-43')
        ->and($results[1]->assigneeEmail)->toBeNull();
    Http::assertSent(fn (Request $request): bool => $request['variables'] === ['term' => 'thing', 'first' => 5]);
});

it('adds and removes a thread attachment', function () {
    Http::fake(['api.linear.app/graphql' => Http::sequence()
        ->push(['data' => ['attachmentCreate' => ['success' => true, 'attachment' => ['id' => 'attachment-1']]]])
        ->push(['data' => ['attachmentDelete' => ['success' => true]]]),
    ]);
    $client = app(LinearIssueClient::class);

    expect($client->addThreadAttachment('issue-uuid-001', 'Yak thread', 'https://yak.test/t/1'))->toBe('attachment-1')
        ->and($client->removeAttachment('attachment-1'))->toBeTrue();
});

it('takes a pull request off one ticket and leaves it on the others', function () {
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

it('sets the state and the assignee by email', function () {
    Http::fake(['api.linear.app/graphql' => Http::sequence()
        ->push(['data' => ['issueUpdate' => ['success' => true]]])
        ->push(['data' => ['users' => ['nodes' => [['id' => 'user-1']]]]])
        ->push(['data' => ['issueUpdate' => ['success' => true]]]),
    ]);
    $client = app(LinearIssueClient::class);

    expect($client->setState('issue-uuid-001', 'state-done'))->toBeTrue()
        ->and($client->setAssignee('issue-uuid-001', 'ada@example.com'))->toBeTrue();
    Http::assertSent(fn (Request $request): bool => ($request['variables']['email'] ?? null) === 'ada@example.com');
    Http::assertSent(fn (Request $request): bool => ($request['variables']['assigneeId'] ?? null) === 'user-1');
});

it('does not assign when no Linear user has that email', function () {
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => ['users' => ['nodes' => []]]])]);

    expect(app(LinearIssueClient::class)->setAssignee('issue-uuid-001', 'nobody@example.com'))->toBeFalse();
    Http::assertSentCount(1);
});

it('opens an agent session on a ticket', function () {
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => ['agentSessionCreateOnIssue' => [
        'success' => true,
        'agentSession' => ['id' => 'session-1'],
    ]]])]);

    expect(app(LinearIssueClient::class)->openAgentSession('issue-uuid-001'))->toBe('session-1');
});

it('returns false when Linear refuses', function () {
    Http::fake(['api.linear.app/graphql' => Http::sequence()
        ->push(['data' => ['issueUpdate' => ['success' => false]]])
        ->push([], 500)
        ->push(['errors' => [['message' => 'Forbidden']]]),
    ]);
    $client = app(LinearIssueClient::class);

    expect($client->setState('issue-uuid-001', 'state-done'))->toBeFalse()
        ->and($client->setState('issue-uuid-001', 'state-done'))->toBeFalse()
        ->and($client->removeAttachment('attachment-1'))->toBeFalse();
});

it('swallows connection failures and missing connections', function () {
    Http::fake(fn () => throw new ConnectionException('timeout'));
    $client = app(LinearIssueClient::class);

    expect($client->find('ENG-1'))->toBeNull()
        ->and($client->search('x'))->toBe([])
        ->and($client->openAgentSession('issue-uuid-001'))->toBeNull();

    LinearOauthConnection::query()->delete();
    Http::fake();

    expect($client->setState('issue-uuid-001', 'state-done'))->toBeFalse();
    Http::assertNothingSent();
});

it('resolves the done state of the ticket team', function () {
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => ['issue' => ['team' => ['states' => ['nodes' => [
        ['id' => 'state-progress', 'name' => 'In Progress', 'type' => 'started', 'position' => 2],
        ['id' => 'state-canceled', 'name' => 'Canceled', 'type' => 'canceled', 'position' => 6],
        ['id' => 'state-shipped', 'name' => 'Shipped', 'type' => 'completed', 'position' => 5],
        ['id' => 'state-done', 'name' => 'Done', 'type' => 'completed', 'position' => 4],
    ]]]]]])]);

    expect(app(WorkflowStateResolver::class)->doneForIssue('issue-uuid-001'))->toBe('state-done');
});

function expireLinearConnectionWithoutRefreshToken(): void
{
    LinearOauthConnection::query()->delete();
    LinearOauthConnection::factory()->create(['refresh_token' => null, 'expires_at' => now()->subMinute()]);
}

it('logs a failed token refresh from the notification driver to the default channel', function () {
    expireLinearConnectionWithoutRefreshToken();
    Log::shouldReceive('driver')->once()->andReturnSelf();
    Log::shouldReceive('warning')->once()->with('LinearNotificationDriver skipped: refresh failed', Mockery::on(
        fn (array $context): bool => array_keys($context) === ['message'],
    ));

    app(NotificationDriver::class)->postAgentActivity('session-1', 'thought', 'hello');
});

it('logs a failed token refresh from the issue fetcher to the yak channel', function () {
    expireLinearConnectionWithoutRefreshToken();
    Log::shouldReceive('channel')->with('yak')->once()->andReturnSelf();
    Log::shouldReceive('warning')->once()->with('LinearIssueFetcher: OAuth refresh failed', Mockery::on(
        fn (array $context): bool => array_keys($context) === ['error'],
    ));

    app(IssueFetcher::class)->labelNames('ENG-1');
});

it('reads an entity-not-found error as gone and any other error as failed', function () {
    Http::fake(['api.linear.app/graphql' => Http::sequence()
        ->push(['data' => null, 'errors' => [['message' => 'Entity not found: Issue - Could not find referenced Issue.']]])
        ->push(['data' => null, 'errors' => [['message' => 'Rate limited']]])
        ->push('', 500),
    ]);
    $client = app(LinearIssueClient::class);

    expect($client->lookup('ENG-1')->outcome)->toBe('gone')
        ->and($client->lookup('ENG-1')->outcome)->toBe('failed')
        ->and($client->lookup('ENG-1')->outcome)->toBe('failed');
});

it('accepts lowercase identifiers and sends them uppercase', function () {
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => ['issue' => linearIssueNode()]])]);
    $client = app(LinearIssueClient::class);

    expect($client->isReference('eng-42'))->toBeTrue()
        ->and($client->find('eng-42')->identifier)->toBe('ENG-42');
    Http::assertSent(fn (Request $request): bool => $request['variables']['id'] === 'ENG-42');
});

it('matches the assignee email without regard to case', function () {
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => ['users' => ['nodes' => []]]])]);

    app(LinearIssueClient::class)->setAssignee('issue-uuid-001', 'Ada@Example.com');

    Http::assertSent(fn (Request $request): bool => str_contains($request['query'], 'eqIgnoreCase'));
});
