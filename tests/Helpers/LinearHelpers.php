<?php

use App\Channels\Linear\LinearIssueClient;
use App\Models\LinearOauthConnection;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\User;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use Illuminate\Support\Str;

const TEST_YAK_ACTOR_ID = 'yak-actor-id';
const TEST_WORKSPACE_ID = 'workspace-uuid-001';
const TEST_LINEAR_PERSON_EMAIL = 'test.person@example.com';

function signLinearPayload(string $body, string $secret): string
{
    return hash_hmac('sha256', $body, $secret);
}

function enableLinearChannel(): string
{
    $secret = 'test-linear-webhook-secret';

    config()->set('yak.channels.linear', [
        'driver' => 'linear',
        'webhook_secret' => $secret,
        'oauth_client_id' => 'cid-test',
        'oauth_client_secret' => 'csecret-test',
        'oauth_redirect_uri' => 'http://localhost/auth/linear/callback',
        'oauth_scopes' => 'read,write,app:assignable,app:mentionable',
    ]);

    (new ChannelServiceProvider(app()))->boot();

    if (User::findByEmail(TEST_LINEAR_PERSON_EMAIL) === null) {
        User::factory()->create(['name' => 'Test person', 'email' => TEST_LINEAR_PERSON_EMAIL]);
    }

    return $secret;
}

function linearConnection(string $workspaceId = TEST_WORKSPACE_ID, string $actorId = TEST_YAK_ACTOR_ID): LinearOauthConnection
{
    return LinearOauthConnection::factory()->create([
        'workspace_id' => $workspaceId,
        'installer_user_id' => $actorId,
    ]);
}

/**
 * Linear with one issue, attached to every pull request. The person who asks is in the given teams.
 *
 * @param  list<string>  $teamsOfPerson
 */
function linearIssueOfTeam(string $identifier, bool $isPrivate, array $teamsOfPerson = []): void
{
    linearConnection();
    $url = "https://linear.app/acme/issue/{$identifier}";
    $linear = test()->mock(LinearIssueClient::class);
    $linear->shouldReceive('ticketsOfPullRequestOrFail')->andReturn([$identifier]);
    $linear->shouldReceive('ticketsOrFail')->andReturn(['person' => 'Jane', 'urlKey' => 'acme', 'cutOff' => [], 'tickets' => [], 'teams' => array_map(fn (string $key): array => ['key' => $key, 'name' => $key, 'hasCycles' => false, 'active' => null, 'next' => null], $teamsOfPerson)]);
    $linear->shouldReceive('ticketTextOrFail')->andReturn([
        'identifier' => $identifier, 'title' => 'Rotate the keys', 'url' => $url, 'description' => 'The old keys are in the backup.', 'assigneeName' => null, 'assigneeEmail' => null,
        'ticket' => ['identifier' => $identifier, 'title' => 'Rotate the keys', 'url' => $url, 'teamKey' => Str::before($identifier, '-'), 'isTeamPrivate' => $isPrivate, 'stateName' => 'Todo', 'stateColor' => '#000', 'stateType' => 'unstarted', 'stateProgress' => 0, 'priority' => 1, 'estimate' => null, 'labels' => []],
        'parent' => null, 'children' => [], 'relations' => [], 'mentions' => [], 'comments' => [],
    ]);
}

function agentSessionCreatedPayload(array $overrides = []): string
{
    $issue = [
        'id' => $overrides['issueId'] ?? 'issue-uuid-001',
        'identifier' => $overrides['identifier'] ?? 'ENG-42',
        'title' => $overrides['title'] ?? 'Fix the broken auth flow',
        'description' => $overrides['description'] ?? 'Intermittent 500 on login.',
        'url' => $overrides['url'] ?? 'https://linear.app/team/issue/ENG-42',
    ];

    if (array_key_exists('labels', $overrides)) {
        $issue['labels'] = $overrides['labels'];
    }

    $agentSession = [
        'id' => $overrides['sessionId'] ?? 'session-uuid-001',
        'issue' => $issue,
        'promptContext' => $overrides['promptContext'] ?? '',
    ];

    $agentSession['creator'] = ['id' => 'user-uuid-001', 'name' => $overrides['creatorName'] ?? null, 'email' => array_key_exists('creatorEmail', $overrides) ? $overrides['creatorEmail'] : TEST_LINEAR_PERSON_EMAIL];

    return (string) json_encode(array_filter([
        'type' => 'AgentSessionEvent',
        'action' => 'created',
        'organizationId' => $overrides['workspaceId'] ?? TEST_WORKSPACE_ID,
        'actor' => $overrides['actor'] ?? null,
        'agentSession' => $agentSession,
    ]));
}

function postLinearWebhook(string $body, string $secret, string $eventHeader = 'AgentSessionEvent')
{
    $signature = signLinearPayload($body, $secret);

    return test()->call('POST', '/webhooks/linear', content: $body, server: [
        'HTTP_Linear-Signature' => $signature,
        'HTTP_Linear-Event' => $eventHeader,
        'CONTENT_TYPE' => 'application/json',
    ]);
}

/**
 * Links a Linear ticket to the task's thread, creating the thread when the task has none. The ticket and its agent
 * session default to the ones the task carries.
 *
 * @param  array<string, mixed>  $attributes
 */
function linkLinearIssue(YakTask $task, array $attributes = []): ThreadLinearIssue
{
    if ($task->thread_id === null) {
        $task->update(['thread_id' => Thread::factory()->create()->id]);
    }

    $context = json_decode((string) $task->context, true);

    return ThreadLinearIssue::factory()->create([
        'thread_id' => Thread::query()->withoutGlobalScopes()->find($task->thread_id)->rootThread()->id,
        'linear_issue_id' => is_array($context) && ! empty($context['linear_issue_id']) ? $context['linear_issue_id'] : (string) $task->external_id,
        'agent_session_id' => $task->linear_agent_session_id,
        'origin' => 'started_thread',
        'state_type' => null,
        'state_name' => null,
        ...$attributes,
    ]);
}
