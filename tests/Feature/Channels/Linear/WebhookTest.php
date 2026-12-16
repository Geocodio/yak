<?php

use App\Channels\Linear\NotificationDriver as LinearNotificationDriver;
use App\Enums\NotificationType;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadSource;
use App\Jobs\ResearchYakJob;
use App\Jobs\RunYakJob;
use App\Jobs\SendEarlyWarningJob;
use App\Jobs\SendNotificationJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\LinearOauthConnection;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

function agentSessionPromptedPayload(array $overrides = []): string
{
    return (string) json_encode([
        'type' => 'AgentSessionEvent',
        'action' => 'prompted',
        'organizationId' => $overrides['workspaceId'] ?? TEST_WORKSPACE_ID,
        'agentSession' => [
            'id' => $overrides['sessionId'] ?? 'session-uuid-001',
        ],
        'agentActivity' => [
            'user' => ['name' => 'Test person', 'email' => $overrides['actorEmail'] ?? TEST_LINEAR_PERSON_EMAIL],
            'body' => $overrides['body'] ?? 'A follow-up message from the user',
        ],
    ]);
}

// --- Signature verification ---

it('rejects requests with invalid Linear signature', function () {
    enableLinearChannel();
    linearConnection();

    test()->call('POST', '/webhooks/linear', content: agentSessionCreatedPayload(), server: [
        'HTTP_Linear-Signature' => 'invalid',
        'HTTP_Linear-Event' => 'AgentSessionEvent',
        'CONTENT_TYPE' => 'application/json',
    ])->assertForbidden();
});

it('rejects requests with missing Linear signature', function () {
    enableLinearChannel();
    linearConnection();

    test()->call('POST', '/webhooks/linear', content: agentSessionCreatedPayload(), server: [
        'HTTP_Linear-Event' => 'AgentSessionEvent',
        'CONTENT_TYPE' => 'application/json',
    ])->assertForbidden();
});

// --- AgentSessionEvent.created creates a task ---

it('creates a fix task when an AgentSessionEvent.created webhook arrives', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])]);
    Repository::factory()->default()->create(['slug' => 'my-app']);

    postLinearWebhook(agentSessionCreatedPayload(), $secret)->assertSuccessful();

    $task = YakTask::first();
    expect($task)->not->toBeNull();
    expect($task->source)->toBe('linear');
    expect($task->external_id)->toBe('LINEAR-ENG-42');
    expect($task->external_url)->toBe('https://linear.app/team/issue/ENG-42');
    expect($task->repo)->toBe('my-app');
    expect($task->mode)->toBe(TaskMode::Fix);
    expect($task->status)->toBe(TaskStatus::Pending);
    expect($task->linear_agent_session_id)->toBe('session-uuid-001');
    expect($task->thread->source)->toBe(ThreadSource::Linear);
    expect($task->description)->toContain('Fix the broken auth flow');

    Queue::assertPushed(RunYakJob::class, fn (RunYakJob $job) => $job->task->id === $task->id);
    Queue::assertPushed(SendEarlyWarningJob::class, fn (SendEarlyWarningJob $job) => $job->task->is($task));
});

it('posts an acknowledgment activity synchronously on pickup', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])]);
    Repository::factory()->default()->create();

    postLinearWebhook(agentSessionCreatedPayload(), $secret)->assertSuccessful();

    // The ack now goes out synchronously (with a personality timeout)
    // rather than through SendNotificationJob, so we assert against the
    // HTTP request to Linear's Agent Activity API directly.
    assertLinearActivity();
});

it('detects research mode from "research" in the issue title', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])]);
    Repository::factory()->default()->create();

    postLinearWebhook(agentSessionCreatedPayload([
        'title' => '[Research] audit deprecated fields',
    ]), $secret)->assertSuccessful();

    expect(YakTask::first()->mode)->toBe(TaskMode::Research);
});

it('detects research mode by fetching labels from Linear when the webhook payload omits them', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake([
        'api.linear.app/graphql' => Http::sequence()
            // First: the GraphQL label fetch triggered by detectMode
            ->push([
                'data' => ['issue' => ['labels' => ['nodes' => [['name' => 'Research']]]]],
            ])
            // Subsequent: agent activity posts
            ->push(['data' => ['agentActivityCreate' => ['success' => true]]])
            ->whenEmpty(Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])),
    ]);
    Repository::factory()->default()->create();

    postLinearWebhook(agentSessionCreatedPayload([
        'title' => 'Replace AWS Inspector with reliable host-level monitoring',
        // No 'labels' key on purpose — mirrors Linear's real payload.
    ]), $secret)->assertSuccessful();

    expect(YakTask::first()->mode)->toBe(TaskMode::Research);
});

it('falls back to fix mode when the Linear label fetch fails', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake([
        'api.linear.app/graphql' => Http::response([], 500),
    ]);
    Repository::factory()->default()->create();

    postLinearWebhook(agentSessionCreatedPayload([
        'title' => 'Fix login flow bug',
    ]), $secret)->assertSuccessful();

    expect(YakTask::first()->mode)->toBe(TaskMode::Fix);
});

it('detects research mode from a "research" label (flat array shape)', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])]);
    Repository::factory()->default()->create();

    postLinearWebhook(agentSessionCreatedPayload([
        'title' => 'Replace AWS Inspector with vulnerability monitoring',
        'labels' => [
            ['name' => 'security'],
            ['name' => 'research'],
        ],
    ]), $secret)->assertSuccessful();

    expect(YakTask::first()->mode)->toBe(TaskMode::Research);
});

it('detects research mode from a "research" label (GraphQL connection shape)', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])]);
    Repository::factory()->default()->create();

    postLinearWebhook(agentSessionCreatedPayload([
        'title' => 'Evaluate options for host-level monitoring',
        'labels' => [
            'nodes' => [
                ['name' => 'Research'],  // case-insensitive match
            ],
        ],
    ]), $secret)->assertSuccessful();

    expect(YakTask::first()->mode)->toBe(TaskMode::Research);
});

it('stays in fix mode when neither title nor labels indicate research', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])]);
    Repository::factory()->default()->create();

    postLinearWebhook(agentSessionCreatedPayload([
        'title' => 'Fix the login bug',
        'labels' => [['name' => 'bug'], ['name' => 'priority']],
    ]), $secret)->assertSuccessful();

    expect(YakTask::first()->mode)->toBe(TaskMode::Fix);
});

it('dispatches ResearchYakJob (not RunYakJob) for research-mode tasks', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])]);
    Repository::factory()->default()->create();

    postLinearWebhook(agentSessionCreatedPayload([
        'title' => 'Research: inventory all jobs',
    ]), $secret)->assertSuccessful();

    Queue::assertPushed(ResearchYakJob::class);
    Queue::assertNotPushed(RunYakJob::class);
});

it('dispatches RunYakJob for fix-mode tasks', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])]);
    Repository::factory()->default()->create();

    postLinearWebhook(agentSessionCreatedPayload(), $secret)->assertSuccessful();

    Queue::assertPushed(RunYakJob::class);
    Queue::assertNotPushed(ResearchYakJob::class);
});

it('detects repo from "repo:" mention in the issue description', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])]);
    Repository::factory()->create(['slug' => 'acme/api']);

    postLinearWebhook(agentSessionCreatedPayload([
        'description' => 'The auth middleware is broken. repo: acme/api',
    ]), $secret)->assertSuccessful();

    expect(YakTask::first()->repo)->toBe('acme/api');
});

it('asks which repo to use instead of dispatching when routing is unsure', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])]);
    Repository::factory()->create(['slug' => 'other-repo']);
    Repository::factory()->default()->create(['slug' => 'default-repo']);

    postLinearWebhook(agentSessionCreatedPayload(['description' => 'No repo mentioned here.', 'sessionId' => 'session-ask']), $secret)
        ->assertSuccessful();

    $task = YakTask::firstOrFail();
    expect($task->repo)->toBe('unknown')
        ->and($task->status)->toBe(TaskStatus::AwaitingClarification)
        ->and($task->clarification_options)->toEqualCanonicalizing(['other-repo', 'default-repo'])
        ->and($task->clarification_expires_at)->toBeNull()
        ->and($task->clarification_reminder_at)->not->toBeNull();

    Queue::assertNotPushed(RunYakJob::class);

    Http::assertSent(function ($request): bool {
        $content = $request['variables']['input']['content'] ?? [];

        return ($content['type'] ?? null) === 'elicitation'
            && str_contains($content['body'] ?? '', '1. ')
            && str_contains($content['body'] ?? '', '2. ')
            && str_contains($content['body'] ?? '', 'default-repo');
    });

    Http::assertSent(fn ($request): bool => str_contains($request['query'] ?? '', 'agentSessionUpdate'));

    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Clarification
        && $job->directMessagesOnly === true);
});

it('does not create a duplicate task for the same Linear issue', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])]);
    Repository::factory()->default()->create();

    YakTask::factory()->create([
        'source' => 'linear',
        'external_id' => 'LINEAR-ENG-42',
        'status' => TaskStatus::Running,
    ]);

    postLinearWebhook(agentSessionCreatedPayload(), $secret)->assertSuccessful();

    expect(YakTask::where('external_id', 'LINEAR-ENG-42')->count())->toBe(1);
    Queue::assertNotPushed(RunYakJob::class);
});

it('starts a new task when an issue whose earlier task finished is delegated again', function (TaskStatus $finishedStatus) {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])]);
    Repository::factory()->default()->create();

    YakTask::factory()->create([
        'source' => 'linear',
        'external_id' => 'LINEAR-ENG-42',
        'status' => $finishedStatus,
    ]);

    postLinearWebhook(agentSessionCreatedPayload(), $secret)->assertSuccessful();

    expect(YakTask::where('external_id', 'LINEAR-ENG-42')->count())->toBe(2);
    Queue::assertPushed(RunYakJob::class);
})->with([TaskStatus::Expired, TaskStatus::Failed, TaskStatus::Cancelled, TaskStatus::Success]);

it('ignores webhooks from workspaces with no matching connection', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);

    postLinearWebhook(agentSessionCreatedPayload(['workspaceId' => 'unknown-ws']), $secret)
        ->assertSuccessful();

    expect(YakTask::count())->toBe(0);
    Queue::assertNotPushed(RunYakJob::class);
});

// --- Ignored event types ---

it('ignores unrelated webhook event headers', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);

    postLinearWebhook(agentSessionCreatedPayload(), $secret, eventHeader: 'Issue')
        ->assertSuccessful();

    expect(YakTask::count())->toBe(0);
    Queue::assertNotPushed(RunYakJob::class);
});

// --- AgentSessionEvent.prompted posts an immediate thought ack ---

it('closes prompted sessions it has no task for with a response', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Http::fake(['*' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])]);

    postLinearWebhook(agentSessionPromptedPayload(['sessionId' => 'session-xyz']), $secret)
        ->assertSuccessful();

    Http::assertSent(function ($request): bool {
        if (! str_contains($request->url(), 'linear.app/graphql')) {
            return false;
        }
        $vars = $request->data()['variables'] ?? [];

        return ($vars['input']['agentSessionId'] ?? null) === 'session-xyz'
            && ($vars['input']['content']['type'] ?? null) === 'response';
    });
    Http::assertNotSent(fn ($request): bool => ($request->data()['variables']['input']['content']['type'] ?? null) === 'thought');
});

it('posts a thought activity to Linear within the webhook response (fast ack)', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])]);
    Repository::factory()->default()->create();

    postLinearWebhook(agentSessionCreatedPayload(['sessionId' => 'session-xyz']), $secret)
        ->assertSuccessful();

    Http::assertSent(function ($request): bool {
        if (! str_contains($request->url(), 'linear.app/graphql')) {
            return false;
        }
        $body = $request->data();
        $vars = $body['variables'] ?? [];

        return ($vars['input']['agentSessionId'] ?? null) === 'session-xyz'
            && ($vars['input']['content']['type'] ?? null) === 'thought';
    });
});

it('links the agent session to the task dashboard when a session is created', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['data' => ['agentSessionUpdate' => ['success' => true]]])]);
    Repository::factory()->default()->create();

    postLinearWebhook(agentSessionCreatedPayload(['sessionId' => 'session-xyz']), $secret)
        ->assertSuccessful();

    $task = YakTask::where('linear_agent_session_id', 'session-xyz')->firstOrFail();

    Http::assertSent(function ($request) use ($task): bool {
        $body = $request->data();

        return str_contains($body['query'] ?? '', 'agentSessionUpdate')
            && ($body['variables']['id'] ?? null) === 'session-xyz'
            && str_ends_with($body['variables']['input']['externalUrls'][0]['url'] ?? '', '/threads/' . $task->thread()->first()->public_id);
    });
});

// --- Notification Driver posts agent activities ---

it('LinearNotificationDriver posts a thought activity for progress notifications', function () {
    Http::fake(['*' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])]);

    LinearOauthConnection::factory()->create(['access_token' => 'lin_oauth_access_test']);

    $task = YakTask::factory()->create([
        'source' => 'linear',
        'external_id' => 'LINEAR-ENG-99',
        'linear_agent_session_id' => 'session-progress',
    ]);
    linkLinearIssue($task);

    app(LinearNotificationDriver::class)
        ->send($task, NotificationType::Progress, 'Making progress on the bug.');

    Http::assertSent(function ($request): bool {
        $vars = $request->data()['variables'] ?? [];

        return ($vars['input']['agentSessionId'] ?? null) === 'session-progress'
            && ($vars['input']['content']['type'] ?? null) === 'thought'
            && str_contains($vars['input']['content']['body'] ?? '', 'Making progress');
    });
});

it('LinearNotificationDriver posts a response activity for result notifications', function () {
    Http::fake(['*' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])]);
    LinearOauthConnection::factory()->create();

    $task = YakTask::factory()->create([
        'source' => 'linear',
        'external_id' => 'LINEAR-ENG-100',
        'linear_agent_session_id' => 'session-result',
    ]);
    linkLinearIssue($task);

    app(LinearNotificationDriver::class)
        ->send($task, NotificationType::Result, 'PR opened: https://github.com/org/repo/pull/42');

    Http::assertSent(function ($request): bool {
        $vars = $request->data()['variables'] ?? [];

        return ($vars['input']['content']['type'] ?? null) === 'response';
    });
});

it('LinearNotificationDriver posts an error activity for error notifications', function () {
    Http::fake(['*' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])]);
    LinearOauthConnection::factory()->create();

    $task = YakTask::factory()->create([
        'source' => 'linear',
        'external_id' => 'LINEAR-ENG-101',
        'linear_agent_session_id' => 'session-error',
    ]);
    linkLinearIssue($task);

    app(LinearNotificationDriver::class)
        ->send($task, NotificationType::Error, 'Task failed: CI stayed red after retry.');

    Http::assertSent(function ($request): bool {
        $vars = $request->data()['variables'] ?? [];

        return ($vars['input']['content']['type'] ?? null) === 'error';
    });
});

it('LinearNotificationDriver still updates the Linear issue state on result', function () {
    Http::fake(['*' => Http::response(['data' => ['issueUpdate' => ['success' => true]]])]);
    LinearOauthConnection::factory()->create();
    config()->set('yak.channels.linear.done_state_id', 'done-state-uuid');

    $task = YakTask::factory()->create([
        'source' => 'linear',
        'external_id' => 'LINEAR-ENG-102',
        'linear_agent_session_id' => 'session-state',
        'context' => json_encode(['linear_issue_id' => 'uuid-issue']),
    ]);
    linkLinearIssue($task);

    app(LinearNotificationDriver::class)
        ->send($task, NotificationType::Result, 'Done');

    Http::assertSent(function ($request): bool {
        $data = $request->data();
        $vars = $data['variables'] ?? [];

        return str_contains($data['query'] ?? '', 'issueUpdate')
            && ($vars['issueId'] ?? null) === 'uuid-issue'
            && ($vars['stateId'] ?? null) === 'done-state-uuid';
    });
});

it('LinearNotificationDriver is a no-op when no OAuth connection exists', function () {
    Http::fake(['*' => Http::response(['data' => ['success' => true]])]);

    $task = YakTask::factory()->create([
        'source' => 'linear',
        'linear_agent_session_id' => 'session-no-conn',
    ]);
    linkLinearIssue($task);

    app(LinearNotificationDriver::class)
        ->send($task, NotificationType::Progress, 'should not be sent');

    Http::assertNothingSent();
});

it('LinearNotificationDriver is a no-op when the task has no linear_agent_session_id', function () {
    Http::fake(['*' => Http::response(['data' => ['success' => true]])]);
    LinearOauthConnection::factory()->create();

    $task = YakTask::factory()->create([
        'source' => 'linear',
        'linear_agent_session_id' => null,
    ]);

    app(LinearNotificationDriver::class)
        ->send($task, NotificationType::Progress, 'should not be sent');

    Http::assertNothingSent();
});

it('postAgentActivity posts a freeform activity without needing a task', function () {
    Http::fake(['*' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])]);
    LinearOauthConnection::factory()->create();

    app(LinearNotificationDriver::class)
        ->postAgentActivity('session-ad-hoc', type: 'error', body: 'Not supported here.');

    Http::assertSent(function ($request): bool {
        $vars = $request->data()['variables'] ?? [];

        return ($vars['input']['agentSessionId'] ?? null) === 'session-ad-hoc'
            && ($vars['input']['content']['type'] ?? null) === 'error'
            && ($vars['input']['content']['body'] ?? null) === 'Not supported here.';
    });
});

it('records the session creator as starter and the issue assignee as responsible', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => [
        'issue' => ['labels' => ['nodes' => []]],
        'agentSession' => [
            'creator' => ['name' => 'Linear Delegator'],
            'issue' => ['assignee' => ['name' => 'Issue Assignee']],
        ],
        'agentActivityCreate' => ['success' => true],
    ]])]);
    Repository::factory()->default()->create(['slug' => 'my-app']);

    postLinearWebhook(agentSessionCreatedPayload(), $secret)->assertSuccessful();

    $task = YakTask::first();
    expect($task->author_name)->toBe('Linear Delegator')
        ->and($task->responsible_name)->toBe('Issue Assignee');
});

it('makes the starter responsible when the issue has no assignee', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => [
        'issue' => ['labels' => ['nodes' => []]],
        'agentSession' => ['creator' => ['name' => 'Linear Delegator'], 'issue' => ['assignee' => null]],
        'agentActivityCreate' => ['success' => true],
    ]])]);
    Repository::factory()->default()->create(['slug' => 'my-app']);

    postLinearWebhook(agentSessionCreatedPayload(), $secret)->assertSuccessful();

    expect(YakTask::first()->responsible_name)->toBe('Linear Delegator');
});

it('falls back to the payload creator when the Linear people lookup fails', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['api.linear.app/graphql' => Http::response([], 500)]);
    Repository::factory()->default()->create(['slug' => 'my-app']);

    postLinearWebhook(agentSessionCreatedPayload(['creatorName' => 'Payload Creator']), $secret)->assertSuccessful();

    $task = YakTask::first();
    expect($task)->not->toBeNull()
        ->and($task->author_name)->toBe('Payload Creator')
        ->and($task->responsible_name)->toBe('Payload Creator');
});

it('never makes an agent assignee the responsible person', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => [
        'issue' => ['labels' => ['nodes' => []]],
        'agentSession' => [
            'creator' => ['name' => 'Linear Delegator'],
            'issue' => ['assignee' => ['name' => 'Yak Agent', 'app' => true]],
        ],
        'agentActivityCreate' => ['success' => true],
    ]])]);
    Repository::factory()->default()->create(['slug' => 'my-app']);

    postLinearWebhook(agentSessionCreatedPayload(), $secret)->assertSuccessful();

    expect(YakTask::first()->responsible_name)->toBe('Linear Delegator');
});

it('falls back to the webhook actor when no creator is available', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['api.linear.app/graphql' => Http::response([], 500)]);
    Repository::factory()->default()->create(['slug' => 'my-app']);

    postLinearWebhook(agentSessionCreatedPayload(['actor' => ['name' => 'Webhook Actor']]), $secret)->assertSuccessful();

    expect(YakTask::first()->author_name)->toBe('Webhook Actor');
});

it('maps the Linear creator and assignee emails to Yak users', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    $starter = User::factory()->create(['email' => 'delegator@example.com']);
    $assignee = User::factory()->create(['email' => 'assignee@example.com']);
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => [
        'issue' => ['labels' => ['nodes' => []]],
        'agentSession' => [
            'creator' => ['id' => 'linear-user-1', 'name' => 'Linear Delegator', 'email' => 'Delegator@Example.com'],
            'issue' => ['assignee' => ['name' => 'Issue Assignee', 'email' => 'assignee@example.com']],
        ],
        'agentActivityCreate' => ['success' => true],
    ]])]);
    Repository::factory()->default()->create(['slug' => 'my-app']);

    postLinearWebhook(agentSessionCreatedPayload(), $secret)->assertSuccessful();

    $task = YakTask::firstOrFail();
    expect($task->started_by_user_id)->toBe($starter->id)
        ->and($task->responsible_user_id)->toBe($assignee->id)
        ->and(json_decode((string) $task->context, true)['linear_creator_id'])->toBe('linear-user-1');
});

it('creates no task and asks the creator to sign in when no Yak user has their email', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => [
        'issue' => ['labels' => ['nodes' => []]],
        'agentSession' => [
            'creator' => ['id' => 'linear-user-1', 'name' => 'Linear Delegator', 'email' => 'stranger@example.com'],
            'issue' => ['assignee' => ['name' => 'Issue Assignee', 'email' => 'other-stranger@example.com']],
        ],
        'agentActivityCreate' => ['success' => true],
    ]])]);
    Repository::factory()->default()->create(['slug' => 'my-app']);

    postLinearWebhook(agentSessionCreatedPayload(), $secret)->assertSuccessful()->assertWebhookJsonPath('skipped', 'person has no yak account');

    expect(YakTask::count())->toBe(0);
    Queue::assertNothingPushed();
    Http::assertSent(fn ($request) => str_contains((string) json_encode($request->data()), 'Sign in to Yak once with the same email address'));
});

it('creates no task when Linear names no creator email', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['api.linear.app/graphql' => Http::response([], 500)]);
    Repository::factory()->default()->create(['slug' => 'my-app']);

    postLinearWebhook(agentSessionCreatedPayload(['creatorEmail' => null]), $secret)->assertSuccessful();

    expect(YakTask::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('refuses a prompt whose writer has no Yak account even when the session creator has one', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])]);
    YakTask::factory()->running()->create(['source' => 'linear', 'linear_agent_session_id' => 'session-uuid-001']);
    $payload = json_decode(agentSessionPromptedPayload(['actorEmail' => 'stranger@example.com']), true);
    $payload['agentSession']['creator'] = ['name' => 'Test person', 'email' => TEST_LINEAR_PERSON_EMAIL];

    postLinearWebhook((string) json_encode($payload), $secret)->assertSuccessful()->assertWebhookJsonPath('skipped', 'person has no yak account');

    expect(PendingSteeringMessage::count())->toBe(0);
});

it('reads the prompt writer from the actor when the agent activity names no user', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])]);
    YakTask::factory()->running()->create(['source' => 'linear', 'linear_agent_session_id' => 'session-uuid-001']);
    $payload = json_decode(agentSessionPromptedPayload(), true);
    unset($payload['agentActivity']['user']);
    $payload['actor'] = ['name' => 'Test person', 'email' => TEST_LINEAR_PERSON_EMAIL];

    postLinearWebhook((string) json_encode($payload), $secret)->assertSuccessful()->assertWebhookJsonPath('handled', 'steering');
});

it('refuses a prompt from a person without a Yak account', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])]);
    $task = YakTask::factory()->running()->create(['source' => 'linear', 'linear_agent_session_id' => 'session-uuid-001']);
    linkLinearIssue($task);

    postLinearWebhook(agentSessionPromptedPayload(['actorEmail' => 'stranger@example.com']), $secret)
        ->assertSuccessful()->assertWebhookJsonPath('skipped', 'person has no yak account');

    expect(PendingSteeringMessage::count())->toBe(0);
    Queue::assertNothingPushed();
});
