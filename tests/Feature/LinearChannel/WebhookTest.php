<?php

use App\Ai\Agents\TaskIntentClassifier;
use App\Channels\Linear\InputDriver;
use App\Enums\NotificationType;
use App\Enums\RepositoryPermission;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadSource;
use App\Jobs\ResearchYakJob;
use App\Jobs\RunYakJob;
use App\Jobs\SendEarlyWarningJob;
use App\Jobs\SendNotificationJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    $this->secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
});

/**
 * @param  array<string, mixed>|null  $lookup  what Linear answers about the issue and the session
 */
function linearchannelFakeLinear(?array $lookup = null, int $status = 200): void
{
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => ['agentActivityCreate' => ['success' => true], ...$lookup ?? []]], $status)]);
}

function linearchannelSignedPost(string $body, ?string $signature, string $event = 'AgentSessionEvent', string $delivery = ''): TestResponse
{
    return test()->call('POST', '/webhooks/linear', content: $body, server: array_filter([
        'HTTP_Linear-Signature' => $signature,
        'HTTP_Linear-Event' => $event,
        'HTTP_Linear-Delivery' => $delivery,
        'CONTENT_TYPE' => 'application/json',
    ]));
}

function linearchannelSaid(string $text): void
{
    Http::assertSent(fn ($request): bool => str_contains((string) json_encode($request->data(), JSON_UNESCAPED_SLASHES), $text));
}

/** @param  array<string, mixed>  $overrides */
function linearchannelCreate(array $overrides = []): TestResponse
{
    return postLinearWebhook(agentSessionCreatedPayload($overrides), test()->secret)->assertSuccessful();
}

/** @param  array<string, mixed>  $notification */
function linearchannelInbox(array $notification, array $actor = [], string $workspace = TEST_WORKSPACE_ID): TestResponse
{
    $body = (string) json_encode(['action' => 'create', 'organizationId' => $workspace, 'notification' => $notification, ...($actor === [] ? [] : ['actor' => $actor])]);

    return postLinearWebhook($body, test()->secret, 'InboxNotificationEvent')->assertSuccessful();
}

function linearchannelRunningTask(TaskStatus $status = TaskStatus::Running): YakTask
{
    return YakTask::factory()->create([
        'source' => 'linear',
        'status' => $status,
        'linear_agent_session_id' => 'session-unassign',
        'context' => json_encode(['linear_issue_id' => 'issue-abc', 'linear_creator_id' => 'linear-creator']),
    ]);
}

it('rejects a webhook without the right signature', function (?string $signature) {
    linearchannelSignedPost(agentSessionCreatedPayload(), $signature)->assertForbidden();

    Queue::assertNothingPushed();
    expect(YakTask::count())->toBe(0);
})->with([
    'missing' => null,
    'nonsense' => 'invalid',
    'signed with another secret' => fn () => signLinearPayload(agentSessionCreatedPayload(), 'other-secret'),
]);

it('queues nothing for an event it must not act on', function (array $overrides, string $event, string $reason, ?int $age) {
    $body = agentSessionCreatedPayload($overrides);
    if ($age !== null) {
        $body = (string) json_encode([...json_decode($body, true), 'webhookTimestamp' => now()->subSeconds($age)->getTimestampMs()]);
    }

    linearchannelSignedPost($body, signLinearPayload($body, $this->secret), $event)->assertOk()->assertJsonPath('skipped', $reason);

    Queue::assertNothingPushed();
})->with([
    'five minutes old' => [[], 'AgentSessionEvent', 'stale webhook', 300],
    'from the future' => [[], 'AgentSessionEvent', 'stale webhook', -61],
    'another event' => [[], 'Comment', 'unhandled event: Comment', null],
    'unknown workspace' => [['workspaceId' => 'unknown-ws'], 'AgentSessionEvent', 'no connection for workspace', null],
]);

it('ignores a workspace whose connection is disconnected', function () {
    linearConnection('gone-ws')->markDisconnected();

    linearchannelCreate(['workspaceId' => 'gone-ws'])->assertJsonPath('skipped', 'no connection for workspace');
    Queue::assertNothingPushed();
});

it('handles one delivery once, also when Linear sends it again', function () {
    linearchannelFakeLinear();
    Repository::factory()->default()->create();
    $body = (string) json_encode([...json_decode(agentSessionCreatedPayload(), true), 'webhookTimestamp' => now()->subSeconds(50)->getTimestampMs()]);
    $post = fn () => linearchannelSignedPost($body, signLinearPayload($body, $this->secret), delivery: 'delivery-1')->assertOk();

    $post();
    YakTask::sole()->update(['status' => TaskStatus::Failed]);
    $post()->assertJsonPath('skipped', 'duplicate delivery');

    expect(YakTask::count())->toBe(1);
    Queue::assertPushed(RunYakJob::class, 1);
});

it('creates a fix task, tells the session and starts the run', function () {
    config()->set('yak.channels.linear.started_state_id', 'started-state');
    linearchannelFakeLinear();
    Repository::factory()->default()->create(['slug' => 'my-app']);

    linearchannelCreate();

    $task = YakTask::sole();
    expect($task->only(['source', 'external_id', 'external_url', 'repo', 'linear_agent_session_id']))->toBe([
        'source' => 'linear',
        'external_id' => 'LINEAR-ENG-42',
        'external_url' => 'https://linear.app/team/issue/ENG-42',
        'repo' => 'my-app',
        'linear_agent_session_id' => 'session-uuid-001',
    ])
        ->and($task->mode)->toBe(TaskMode::Fix)
        ->and($task->status)->toBe(TaskStatus::Pending)
        ->and($task->thread->source)->toBe(ThreadSource::Linear)
        ->and($task->description)->toContain('Fix the broken auth flow');
    Queue::assertPushed(RunYakJob::class, fn (RunYakJob $job) => $job->task->is($task));
    Queue::assertNotPushed(ResearchYakJob::class);
    Queue::assertPushed(SendEarlyWarningJob::class, fn (SendEarlyWarningJob $job) => $job->task->is($task));
    Http::assertSent(fn ($request): bool => ($request['variables']['input']['agentSessionId'] ?? null) === 'session-uuid-001'
        && $request['variables']['input']['content']['type'] === 'thought');
    Http::assertSent(fn ($request): bool => ($request['variables']['id'] ?? null) === 'session-uuid-001'
        && str_ends_with($request['variables']['input']['externalUrls'][0]['url'] ?? '', '/threads/' . $task->thread->public_id));
    Http::assertSent(fn ($request): bool => ($request['variables']['stateId'] ?? null) === 'started-state');
});

it('starts a research run when the title or a label says research', function (array $overrides, array $lookup) {
    linearchannelFakeLinear($lookup);
    Repository::factory()->default()->create();

    linearchannelCreate($overrides);

    expect(YakTask::sole()->mode)->toBe(TaskMode::Research);
    Queue::assertPushed(ResearchYakJob::class);
    Queue::assertNotPushed(RunYakJob::class);
})->with([
    'title' => [['title' => '[Research] audit deprecated fields'], []],
    'label list' => [['labels' => [['name' => 'security'], ['name' => 'research']]], []],
    'label connection' => [['labels' => ['nodes' => [['name' => 'Research']]]], []],
    'label that only Linear knows' => [[], ['issue' => ['labels' => ['nodes' => [['name' => 'Research']]]]]],
]);

it('stays in fix mode with other labels or when Linear cannot be read', function (int $status) {
    linearchannelFakeLinear(['issue' => ['labels' => ['nodes' => [['name' => 'bug']]]]], $status);
    Repository::factory()->default()->create();

    linearchannelCreate(['labels' => [['name' => 'bug'], ['name' => 'priority']]]);

    expect(YakTask::sole()->mode)->toBe(TaskMode::Fix);
})->with([200, 500]);

it('asks the classifier about research only when title and labels do not say so', function (string $title, bool $isAsked) {
    config()->set('yak.intent_classifier.enabled', true);
    TaskIntentClassifier::fake(['research']);
    linearchannelFakeLinear();
    Repository::factory()->default()->create();

    linearchannelCreate(['title' => $title]);

    expect(YakTask::sole()->mode)->toBe(TaskMode::Research);
    $isAsked
        ? TaskIntentClassifier::assertPrompted(fn (): bool => true)
        : TaskIntentClassifier::assertNeverPrompted();
})->with([
    'a question' => ['Why does the export job retry twice?', true],
    'a title that says research' => ['Research: the export job', false],
]);

it('takes the repository from a repo line', function (string $repository, string $description) {
    linearchannelFakeLinear();
    Repository::factory()->default()->create(['slug' => 'fallback', 'github_full_name' => 'acme/fallback']);
    if ($repository !== 'fallback') {
        Repository::factory()->create(['slug' => $repository, 'github_full_name' => $repository]);
    }

    linearchannelCreate(['description' => $description]);

    expect(YakTask::sole()->repo)->toBe($repository);
})->with([
    'in a sentence' => ['acme/api', 'The auth middleware is broken. repo: acme/api'],
    'a link to GitHub' => ['acme/api', 'Repo: https://github.com/acme/api'],
    'a name with a dot' => ['acme/geocod.io', 'repo: acme/geocod.io'],
    'the word repo alone names nothing' => ['fallback', 'Something broke in the repo: the login fails.'],
]);

it('asks which repository instead of starting when it cannot tell', function () {
    linearchannelFakeLinear();
    Repository::factory()->create(['slug' => 'other-repo']);
    Repository::factory()->default()->create(['slug' => 'default-repo']);

    linearchannelCreate(['description' => 'No repository mentioned.']);

    $task = YakTask::sole();
    expect($task->repo)->toBe('unknown')
        ->and($task->status)->toBe(TaskStatus::AwaitingClarification)
        ->and($task->clarification_options)->toEqualCanonicalizing(['other-repo', 'default-repo'])
        ->and($task->clarification_expires_at)->toBeNull()
        ->and($task->clarification_reminder_at)->not->toBeNull();
    Queue::assertNotPushed(RunYakJob::class);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Clarification && $job->directMessagesOnly);
    Http::assertSent(function ($request): bool {
        $content = $request['variables']['input']['content'] ?? [];

        return ($content['type'] ?? null) === 'elicitation' && str_contains($content['body'], '1. ') && str_contains($content['body'], '2. ') && str_contains($content['body'], 'default-repo');
    });
    linearchannelSaid('agentSessionUpdate');
});

it('creates a second task for an issue only when the first one has finished', function (TaskStatus $status, int $tasks) {
    linearchannelFakeLinear();
    Repository::factory()->default()->create();
    YakTask::factory()->create(['source' => 'linear', 'external_id' => 'LINEAR-ENG-42', 'status' => $status]);

    linearchannelCreate();

    expect(YakTask::where('external_id', 'LINEAR-ENG-42')->count())->toBe($tasks);
    Queue::assertPushed(RunYakJob::class, $tasks - 1);
})->with([
    [TaskStatus::Running, 1],
    [TaskStatus::Expired, 2],
    [TaskStatus::Failed, 2],
    [TaskStatus::Cancelled, 2],
    [TaskStatus::Success, 2],
]);

it('records who started the issue and who is responsible', function (?array $assignee, string $responsible) {
    $starter = User::factory()->create(['email' => 'delegator@example.com']);
    $assigneeUser = User::factory()->create(['email' => 'assignee@example.com']);
    linearchannelFakeLinear(['agentSession' => [
        'creator' => ['id' => 'linear-user-1', 'name' => 'Linear Delegator', 'email' => 'Delegator@Example.com'],
        'issue' => ['assignee' => $assignee],
    ]]);
    Repository::factory()->default()->create();

    linearchannelCreate();

    $task = YakTask::sole();
    expect($task->author_name)->toBe('Linear Delegator')
        ->and($task->started_by_user_id)->toBe($starter->id)
        ->and($task->responsible_name)->toBe($responsible)
        ->and($task->responsible_user_id)->toBe($responsible === 'Linear Delegator' ? $starter->id : $assigneeUser->id)
        ->and(json_decode((string) $task->context, true)['linear_creator_id'])->toBe('linear-user-1');
    Http::assertSent(fn ($request): bool => str_contains((string) ($request['query'] ?? ''), 'agentSession(id: $id) { creator { id name email }')
        && $request['variables'] === ['id' => 'session-uuid-001']);
})->with([
    'an assignee' => [['name' => 'Issue Assignee', 'email' => 'assignee@example.com'], 'Issue Assignee'],
    'no assignee' => [null, 'Linear Delegator'],
    'an agent as assignee' => [['name' => 'Yak Agent', 'email' => 'assignee@example.com', 'app' => true], 'Linear Delegator'],
]);

it('names the creator from the webhook when Linear cannot be asked', function (array $overrides, string $name) {
    linearchannelFakeLinear(status: 500);
    Repository::factory()->default()->create();

    linearchannelCreate($overrides);

    expect(YakTask::sole()->only(['author_name', 'responsible_name']))->toBe(['author_name' => $name, 'responsible_name' => $name]);
})->with([
    'the session creator' => [['creatorName' => 'Payload Creator', 'actor' => ['name' => 'Webhook Actor']], 'Payload Creator'],
    'else the actor' => [['actor' => ['name' => 'Webhook Actor']], 'Webhook Actor'],
]);

it('starts nothing for a creator without a Yak account', function (array $overrides) {
    linearchannelFakeLinear();
    Repository::factory()->default()->create();

    linearchannelCreate($overrides)->assertWebhookJsonPath('skipped', 'person has no yak account');

    expect(YakTask::count())->toBe(0);
    Queue::assertNothingPushed();
    linearchannelSaid('Sign in to Yak once with the same email address');
})->with([
    'an unknown email' => [['creatorEmail' => 'stranger@example.com']],
    'no email' => [['creatorEmail' => null]],
]);

it('starts only in a repository that the creator can open on GitHub', function (string $email, string $description, ?string $refusal) {
    askGitHubWhoOpensRepositories();
    linearchannelFakeLinear();
    $api = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);
    $site = Repository::factory()->create(['slug' => 'acme/site', 'github_full_name' => 'acme/site']);
    Repository::factory()->create(['slug' => 'payroll', 'github_full_name' => 'acme/payroll', 'people_read_at' => now()]);
    letOpen($api, RepositoryPermission::Write, User::factory()->withGitHub(101, 'jane')->create(['email' => 'jane@example.com']));
    letOpen($site, RepositoryPermission::Write, User::factory()->withGitHub(102, 'priya')->create());

    $response = linearchannelCreate(['creatorEmail' => $email, 'description' => $description]);

    if ($refusal === null) {
        expect(YakTask::sole()->repo)->toBe('acme/api');

        return;
    }

    $response->assertWebhookJsonPath('skipped', 'repository_refused');
    expect(YakTask::count())->toBe(0);
    Queue::assertNothingPushed();
    linearchannelSaid($refusal);
})->with([
    'no GitHub' => [TEST_LINEAR_PERSON_EMAIL, '--repo=acme/api', 'I need to know who you are on GitHub before I can start. Connect GitHub at '],
    'closed to them' => ['jane@example.com', '--repo=acme/site', 'I cannot find acme/site among the repositories that you can open on GitHub.'],
    'no such repository' => ['jane@example.com', 'repo: acme/nothing', 'I cannot find acme/nothing among the repositories that you can open on GitHub.'],
    'no such short name' => ['jane@example.com', 'repo: nothing', 'I cannot find nothing among the repositories that you can open on GitHub.'],
    'closed to everyone' => ['jane@example.com', 'repo: payroll', 'I cannot find payroll among the repositories that you can open on GitHub.'],
    'one they can open' => ['jane@example.com', '--repo=acme/api', null],
]);

it('offers only the repositories that the creator can open in the question which repository', function () {
    askGitHubWhoOpensRepositories();
    linearchannelFakeLinear();
    $jane = User::factory()->withGitHub(101, 'jane')->create(['email' => 'jane@example.com']);
    foreach (['acme/api', 'acme/docs', 'acme/site'] as $name) {
        $repository = Repository::factory()->create(['slug' => $name, 'github_full_name' => $name]);
        letOpen($repository, RepositoryPermission::Read, ...($name === 'acme/site' ? [] : [$jane]));
    }

    linearchannelCreate(['creatorEmail' => 'jane@example.com']);

    expect(YakTask::sole()->clarification_options)->toEqualCanonicalizing(['acme/api', 'acme/docs']);
});

it('parses a created session into a task description', function () {
    linearchannelFakeLinear();
    $xml = '<primary-directive-thread><comment author="Jane">Please handle this</comment></primary-directive-thread>';

    $description = (new InputDriver)->parse(Request::create('/webhooks/linear', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: agentSessionCreatedPayload(['promptContext' => $xml])));

    expect([$description->channel, $description->externalId, $description->title])->toBe(['linear', 'LINEAR-ENG-42', 'Fix the broken auth flow'])
        ->and($description->body)->toStartWith("Fix the broken auth flow\n\nIntermittent 500 on login.\n\n---\n\n## Primary directive")
        ->toContain('Please handle this')
        ->and($description->metadata)->toMatchArray([
            'mode' => TaskMode::Fix->value,
            'linear_issue_id' => 'issue-uuid-001',
            'linear_issue_identifier' => 'ENG-42',
            'linear_issue_url' => 'https://linear.app/team/issue/ENG-42',
            'linear_agent_session_id' => 'session-uuid-001',
        ]);
});

it('finds the repository that an issue names for an automation event', function (array $slugs, bool $isActive, string $name, ?string $found) {
    foreach ($slugs as $slug) {
        Repository::factory()->create(['slug' => $slug, 'github_full_name' => $slug === 'my-cli' ? 'acme/my-cli' : $slug, 'is_active' => $isActive]);
    }

    expect((new InputDriver)->detectRepo("Broken.\nRepo: {$name}"))->toBe($found);
})->with([
    'a link' => [['my-cli'], true, 'https://github.com/acme/my-cli', 'my-cli'],
    'the full name' => [['my-cli'], true, 'acme/my-cli', 'my-cli'],
    'the short name in capitals' => [['my-cli'], true, 'My-CLI', 'my-cli'],
    'switched off, by link' => [['my-cli'], false, 'https://github.com/acme/my-cli', 'my-cli'],
    'switched off, by short name' => [['my-cli'], false, 'my-cli', 'my-cli'],
    'switched off, known by its owner and name' => [['acme/my-cli'], false, 'my-cli', 'acme/my-cli'],
    'two share the short name' => [['acme/my-cli', 'umbrella/my-cli'], true, 'my-cli', 'my-cli'],
    'none' => [['my-cli'], false, 'acme/nothing', null],
]);

it('cancels work in progress when Yak is unassigned from the issue', function (TaskStatus $status) {
    linearchannelFakeLinear();
    $task = linearchannelRunningTask($status);

    linearchannelInbox(['type' => 'issueUnassignedFromYou', 'issue' => ['id' => 'issue-abc']]);

    expect($task->fresh()->status)->toBe(TaskStatus::Cancelled);
    Http::assertSent(fn ($request): bool => ($request['variables']['input']['agentSessionId'] ?? null) === 'session-unassign'
        && ($request['variables']['input']['content']['type'] ?? null) === 'response');
})->with([TaskStatus::Pending, TaskStatus::Running, TaskStatus::AwaitingCi, TaskStatus::AwaitingClarification, TaskStatus::Retrying]);

it('leaves a task alone that only quotes the unassigned issue', function () {
    Http::fake();
    $task = linearchannelRunningTask();
    $task->update(['context' => json_encode(['linear_issue_id' => 'issue-other', 'description' => 'Same cause as issue-abc'])]);

    linearchannelInbox(['type' => 'issueUnassignedFromYou', 'issue' => ['id' => 'issue-abc']]);

    expect($task->fresh()->status)->toBe(TaskStatus::Running);
    Http::assertNothingSent();
});

it('changes nothing for an inbox notification that is no unassignment of this work', function (array $notification, string $workspace, TaskStatus $status) {
    Http::fake();
    $task = linearchannelRunningTask($status);

    linearchannelInbox($notification, workspace: $workspace);

    expect($task->fresh()->status)->toBe($status);
    Http::assertNothingSent();
})->with([
    'a finished task' => [['type' => 'issueUnassignedFromYou', 'issue' => ['id' => 'issue-abc']], TEST_WORKSPACE_ID, TaskStatus::Success],
    'another issue' => [['type' => 'issueUnassignedFromYou', 'issue' => ['id' => 'issue-other']], TEST_WORKSPACE_ID, TaskStatus::Running],
    'a reaction' => [['type' => 'issueEmojiReaction', 'issue' => ['id' => 'issue-abc']], TEST_WORKSPACE_ID, TaskStatus::Running],
    'an assignment' => [['type' => 'issueAssignedToYou', 'issue' => ['id' => 'issue-abc']], TEST_WORKSPACE_ID, TaskStatus::Running],
    'no issue' => [['type' => 'issueUnassignedFromYou'], TEST_WORKSPACE_ID, TaskStatus::Running],
    'an unknown workspace' => [['type' => 'issueUnassignedFromYou', 'issue' => ['id' => 'issue-abc']], 'unknown-workspace', TaskStatus::Running],
    'a wildcard as issue id' => [['type' => 'issueUnassignedFromYou', 'issue' => ['id' => '%']], TEST_WORKSPACE_ID, TaskStatus::Running],
    'a pattern as issue id' => [['type' => 'issueUnassignedFromYou', 'issue' => ['id' => 'issue_ab%']], TEST_WORKSPACE_ID, TaskStatus::Running],
]);

it('tells the starter by direct message when somebody else unassigns Yak', function () {
    linearchannelFakeLinear();
    linearchannelRunningTask();

    linearchannelInbox(['type' => 'issueUnassignedFromYou', 'issue' => ['id' => 'issue-abc']], ['id' => 'linear-other', 'email' => 'other@example.com']);

    Queue::assertPushed(SendNotificationJob::class, 1);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Cancelled && $job->directMessagesOnly);
});

it('sends no direct message when the creator or an unknown actor unassigns Yak', function (array $actor) {
    linearchannelFakeLinear();
    linearchannelRunningTask();

    linearchannelInbox(['type' => 'issueUnassignedFromYou', 'issue' => ['id' => 'issue-abc']], $actor);

    Queue::assertNotPushed(SendNotificationJob::class);
})->with([
    'the creator' => [['id' => 'linear-creator']],
    'unknown' => [[]],
]);
