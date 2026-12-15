<?php

use App\Enums\CoOwnerRequestStatus;
use App\Enums\NotificationType;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\ResearchFollowUpJob;
use App\Jobs\RunFollowUpJob;
use App\Jobs\RunYakJob;
use App\Jobs\SendCoOwnerMessagesJob;
use App\Jobs\SendNotificationJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\CoOwnerRequest;
use App\Models\LinearOauthConnection;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClarificationMessage;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

// Reuse helpers defined in WebhookTest.php (same test suite, loaded by Pest autoloader)

function postLinearPrompted(array $payload, string $secret): TestResponse
{
    $body = (string) json_encode($payload);

    return test()->call('POST', '/webhooks/linear', content: $body, server: [
        'HTTP_Linear-Event' => 'AgentSessionEvent',
        'HTTP_Linear-Signature' => signLinearPayload($body, $secret),
        'CONTENT_TYPE' => 'application/json',
    ]);
}

beforeEach(function (): void {
    $this->secret = enableLinearChannel();

    // Create the OAuth connection so resolveConnection() succeeds.
    LinearOauthConnection::factory()->create([
        'workspace_id' => TEST_WORKSPACE_ID,
        'installer_user_id' => TEST_YAK_ACTOR_ID,
    ]);

    Http::fake(['*' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])]);
});

// --- Follow-up on an open-PR task ---

it('creates a follow-up task and dispatches RunFollowUpJob when prompted on an open-PR task', function (): void {
    Bus::fake()->except(ProcessWebhookJob::class);

    $task = YakTask::factory()->create([
        'source' => 'linear',
        'linear_agent_session_id' => 'sess-1',
        'pr_url' => 'https://github.com/org/repo/pull/10',
        'pr_merged_at' => null,
        'pr_closed_at' => null,
    ]);

    postLinearPrompted([
        'type' => 'AgentSessionEvent',
        'action' => 'prompted',
        'organizationId' => TEST_WORKSPACE_ID,
        'agentSession' => ['id' => 'sess-1'],
        'agentActivity' => ['user' => ['name' => 'Test person', 'email' => TEST_LINEAR_PERSON_EMAIL], 'content' => ['body' => 'also handle empty state']],
    ], $this->secret)->assertSuccessful();

    expect(YakTask::where('parent_task_id', $task->id)->exists())->toBeTrue();
    Bus::assertDispatched(RunFollowUpJob::class);
});

it('follows up on the newest task of the thread that owns the session', function (): void {
    Bus::fake()->except(ProcessWebhookJob::class);

    $root = YakTask::factory()->create(['source' => 'linear', 'linear_agent_session_id' => 'sess-head', 'pr_url' => 'https://github.com/org/repo/pull/10']);
    linkLinearIssue($root);
    $head = YakTask::factory()->create(['thread_id' => $root->thread_id, 'parent_task_id' => $root->id, 'source' => 'slack', 'linear_agent_session_id' => null, 'pr_url' => 'https://github.com/org/repo/pull/10']);

    postLinearPrompted([
        'type' => 'AgentSessionEvent',
        'action' => 'prompted',
        'organizationId' => TEST_WORKSPACE_ID,
        'agentSession' => ['id' => 'sess-head'],
        'agentActivity' => ['user' => ['name' => 'Test person', 'email' => TEST_LINEAR_PERSON_EMAIL], 'content' => ['body' => 'also handle empty state']],
    ], $this->secret)->assertSuccessful();

    expect(YakTask::where('parent_task_id', $head->id)->exists())->toBeTrue();
});

// --- Stop signal cancels the task ---

it('cancels the task when prompted with a stop signal', function (): void {
    Bus::fake()->except(ProcessWebhookJob::class);

    $task = YakTask::factory()->create([
        'source' => 'linear',
        'linear_agent_session_id' => 'sess-1',
        'pr_url' => 'https://github.com/org/repo/pull/10',
        'pr_merged_at' => null,
        'pr_closed_at' => null,
    ]);

    postLinearPrompted([
        'type' => 'AgentSessionEvent',
        'action' => 'prompted',
        'organizationId' => TEST_WORKSPACE_ID,
        'agentSession' => ['id' => 'sess-1'],
        'agentActivity' => ['user' => ['name' => 'Test person', 'email' => TEST_LINEAR_PERSON_EMAIL], 'signal' => 'stop'],
    ], $this->secret)->assertSuccessful();

    $task->refresh();
    expect($task->status->value)->toBe('cancelled');
    expect($task->completed_at)->not->toBeNull();

    Bus::assertNotDispatched(RunFollowUpJob::class);
    expect(YakTask::where('parent_task_id', $task->id)->exists())->toBeFalse();
});

// --- Clarification reply ---

it('answers the single pending question when prompted on an AwaitingClarification task', function (): void {
    Bus::fake()->except(ProcessWebhookJob::class);

    $task = YakTask::factory()->withClarificationQuestions([sampleQuestion('scope', ['Small', 'Large'])->toArray()])->create([
        'source' => 'linear',
        'linear_agent_session_id' => 'sess-2',
    ]);

    postLinearPrompted([
        'type' => 'AgentSessionEvent',
        'action' => 'prompted',
        'organizationId' => TEST_WORKSPACE_ID,
        'agentSession' => ['id' => 'sess-2'],
        'agentActivity' => ['user' => ['name' => 'Test person', 'email' => TEST_LINEAR_PERSON_EMAIL], 'content' => ['body' => 'Here is my clarification']],
    ], $this->secret)->assertSuccessful();

    Bus::assertDispatched(RunYakJob::class);
    Bus::assertNotDispatched(RunFollowUpJob::class);
    expect($task->fresh()->clarificationAnswersAwaitingResume()['answers']['scope']['other'])->toBe('Here is my clarification');
});

it('links to the form instead of dispatching when several questions are pending', function (): void {
    Bus::fake()->except(ProcessWebhookJob::class);

    $task = YakTask::factory()->withClarificationQuestions()->create([
        'source' => 'linear',
        'linear_agent_session_id' => 'sess-multi',
    ]);

    postLinearPrompted([
        'type' => 'AgentSessionEvent',
        'action' => 'prompted',
        'organizationId' => TEST_WORKSPACE_ID,
        'agentSession' => ['id' => 'sess-multi'],
        'agentActivity' => ['user' => ['name' => 'Test person', 'email' => TEST_LINEAR_PERSON_EMAIL], 'content' => ['body' => 'Small']],
    ], $this->secret)->assertSuccessful()->assertWebhookJson(['handled' => 'clarification_form_link']);

    $link = trim((string) json_encode(ClarificationMessage::pointToForm($task->fresh())), '"');

    Http::assertSent(fn ($request): bool => str_contains($request->body(), $link));
    Bus::assertNotDispatched(RunYakJob::class);
    Bus::assertNotDispatched(RunFollowUpJob::class);
});

// --- Merged/closed PR decline ---

it('does not create a follow-up and dispatches nothing when the PR is already merged', function (): void {
    Bus::fake()->except(ProcessWebhookJob::class);

    YakTask::factory()->merged()->create([
        'source' => 'linear',
        'linear_agent_session_id' => 'sess-3',
    ]);

    postLinearPrompted([
        'type' => 'AgentSessionEvent',
        'action' => 'prompted',
        'organizationId' => TEST_WORKSPACE_ID,
        'agentSession' => ['id' => 'sess-3'],
        'agentActivity' => ['user' => ['name' => 'Test person', 'email' => TEST_LINEAR_PERSON_EMAIL], 'content' => ['body' => 'can you also fix the footer']],
    ], $this->secret)->assertSuccessful();

    Bus::assertNotDispatched(RunFollowUpJob::class);
    expect(YakTask::whereNotNull('parent_task_id')->exists())->toBeFalse();
});

// --- Before a PR exists ---

it('queues a steer instead of declining when prompted on a running task with no PR', function (): void {
    Bus::fake()->except(ProcessWebhookJob::class);

    $task = YakTask::factory()->create([
        'source' => 'linear',
        'linear_agent_session_id' => 'sess-4',
        'external_url' => 'https://linear.app/acme/issue/ENG-42',
        'context' => json_encode(['title' => 'Fix the importer', 'linear_issue_identifier' => 'ENG-42']),
        'status' => TaskStatus::Running,
        'pr_url' => null,
    ]);

    postLinearPrompted([
        'type' => 'AgentSessionEvent',
        'action' => 'prompted',
        'organizationId' => TEST_WORKSPACE_ID,
        'agentSession' => ['id' => 'sess-4'],
        'agentActivity' => ['user' => ['name' => 'Test person', 'email' => TEST_LINEAR_PERSON_EMAIL], 'content' => ['body' => 'use the existing helper']],
    ], $this->secret)->assertSuccessful()->assertWebhookJson(['handled' => 'steering']);

    expect(PendingSteeringMessage::where('root_task_id', $task->id)->where('source', 'linear')->value('text'))->toBe('use the existing helper');
    expect(PendingSteeringMessage::where('root_task_id', $task->id)->sole()->channel_card)->toMatchArray(['channel' => 'linear', 'reference' => 'ENG-42', 'title' => 'Fix the importer', 'url' => 'https://linear.app/acme/issue/ENG-42']);
    Bus::assertNotDispatched(RunFollowUpJob::class);
    Http::assertNotSent(fn ($request) => str_contains((string) $request->body(), 'already merged or closed'));
});

it('a linked Linear person\'s reply during a run stores their user id', function (): void {
    Bus::fake()->except(ProcessWebhookJob::class);
    $sam = User::factory()->create(['name' => 'Sam Example', 'email' => 'sam@example.com']);
    $task = YakTask::factory()->create(['source' => 'linear', 'linear_agent_session_id' => 'sess-4', 'status' => TaskStatus::Running, 'pr_url' => null]);

    postLinearPrompted([
        'type' => 'AgentSessionEvent',
        'action' => 'prompted',
        'organizationId' => TEST_WORKSPACE_ID,
        'agentSession' => ['id' => 'sess-4'],
        'agentActivity' => ['user' => ['name' => 'Sam E.', 'email' => 'sam@example.com'], 'content' => ['body' => 'use the existing helper']],
    ], $this->secret)->assertWebhookJson(['handled' => 'steering']);

    expect(PendingSteeringMessage::where('root_task_id', $task->id)->sole()->author_user_id)->toBe($sam->id);
});

it('retries a failed task without a PR when the starter replies', function (): void {
    Queue::fake()->except(ProcessWebhookJob::class);

    $repository = Repository::factory()->create(['slug' => 'acme/widgets', 'is_active' => true]);
    YakTask::factory()->create([
        'source' => 'linear',
        'linear_agent_session_id' => 'sess-retry',
        'repo' => $repository->slug,
        'status' => TaskStatus::Failed,
        'pr_url' => null,
    ]);

    postLinearPrompted([
        'type' => 'AgentSessionEvent',
        'action' => 'prompted',
        'organizationId' => TEST_WORKSPACE_ID,
        'agentSession' => ['id' => 'sess-retry'],
        'agentActivity' => ['user' => ['name' => 'Test person', 'email' => TEST_LINEAR_PERSON_EMAIL], 'content' => ['body' => 'try the other approach']],
    ], $this->secret)->assertSuccessful()->assertWebhookJson(['handled' => 'stopped_task_reply']);

    Queue::assertPushed(RunYakJob::class);
    Http::assertSent(fn ($request) => str_contains((string) $request->body(), 'Trying again with your note.'));
});

// --- Unknown session ---

it('returns 200 and dispatches nothing when the session id matches no task', function (): void {
    Bus::fake()->except(ProcessWebhookJob::class);

    postLinearPrompted([
        'type' => 'AgentSessionEvent',
        'action' => 'prompted',
        'organizationId' => TEST_WORKSPACE_ID,
        'agentSession' => ['id' => 'unknown-session-id'],
        'agentActivity' => ['content' => ['body' => 'hello?']],
    ], $this->secret)->assertSuccessful();

    Bus::assertNotDispatched(RunFollowUpJob::class);
});

it('records the Linear actor name as the follow-up author when present', function (): void {
    Bus::fake()->except(ProcessWebhookJob::class);

    $task = YakTask::factory()->create([
        'source' => 'linear',
        'linear_agent_session_id' => 'sess-au',
        'pr_url' => 'https://github.com/org/repo/pull/11',
        'pr_merged_at' => null,
        'pr_closed_at' => null,
    ]);

    postLinearPrompted([
        'type' => 'AgentSessionEvent',
        'action' => 'prompted',
        'organizationId' => TEST_WORKSPACE_ID,
        'agentSession' => ['id' => 'sess-au'],
        'agentActivity' => ['user' => ['name' => 'Priya Nair', 'email' => TEST_LINEAR_PERSON_EMAIL], 'content' => ['body' => 'tighten the copy']],
    ], $this->secret)->assertSuccessful();

    expect(YakTask::where('parent_task_id', $task->id)->first()->author_name)->toBe('Priya Nair');
});

// --- Reply to a repo question ---

it('resolves the repo from a numeric reply and dispatches RunYakJob', function (): void {
    Queue::fake()->except(ProcessWebhookJob::class);
    Repository::factory()->create(['slug' => 'acme/api']);
    Repository::factory()->create(['slug' => 'acme/billing']);

    $task = YakTask::factory()->create([
        'source' => 'linear',
        'linear_agent_session_id' => 'sess-repo',
        'repo' => 'unknown',
        'session_id' => null,
        'status' => TaskStatus::AwaitingClarification,
        'clarification_options' => ['acme/api', 'acme/billing'],
        'clarification_expires_at' => now()->addDays(3),
    ]);

    postLinearPrompted([
        'type' => 'AgentSessionEvent',
        'action' => 'prompted',
        'organizationId' => TEST_WORKSPACE_ID,
        'agentSession' => ['id' => 'sess-repo'],
        'agentActivity' => ['user' => ['name' => 'Test person', 'email' => TEST_LINEAR_PERSON_EMAIL], 'content' => ['body' => '2']],
    ], $this->secret)->assertSuccessful();

    $task->refresh();
    expect($task->repo)->toBe('acme/billing')
        ->and($task->status)->toBe(TaskStatus::Pending);

    Queue::assertPushed(RunYakJob::class);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Progress
        && $job->message === 'Working in acme/billing now.'
        && $job->personalize === false);
});

it('lists the options again when the reply does not match a repo', function (): void {
    Queue::fake()->except(ProcessWebhookJob::class);
    Repository::factory()->create(['slug' => 'acme/api']);
    Repository::factory()->create(['slug' => 'acme/billing']);

    $task = YakTask::factory()->create([
        'source' => 'linear',
        'linear_agent_session_id' => 'sess-repo2',
        'repo' => 'unknown',
        'session_id' => null,
        'status' => TaskStatus::AwaitingClarification,
        'clarification_options' => ['acme/api', 'acme/billing'],
    ]);

    postLinearPrompted([
        'type' => 'AgentSessionEvent',
        'action' => 'prompted',
        'organizationId' => TEST_WORKSPACE_ID,
        'agentSession' => ['id' => 'sess-repo2'],
        'agentActivity' => ['user' => ['name' => 'Test person', 'email' => TEST_LINEAR_PERSON_EMAIL], 'content' => ['body' => '7']],
    ], $this->secret)->assertSuccessful();

    expect($task->refresh()->repo)->toBe('unknown');

    Queue::assertNotPushed(RunYakJob::class);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Clarification
        && str_contains($job->message, "1. acme/api\n2. acme/billing"));
});

it('still routes a mid-run clarification reply to the job that asked', function (): void {
    Bus::fake()->except(ProcessWebhookJob::class);

    YakTask::factory()->withClarificationQuestions([sampleQuestion('scope', ['A', 'B'])->toArray()])->create([
        'source' => 'linear',
        'linear_agent_session_id' => 'sess-mid',
        'repo' => 'acme/api',
    ]);

    postLinearPrompted([
        'type' => 'AgentSessionEvent',
        'action' => 'prompted',
        'organizationId' => TEST_WORKSPACE_ID,
        'agentSession' => ['id' => 'sess-mid'],
        'agentActivity' => ['user' => ['name' => 'Test person', 'email' => TEST_LINEAR_PERSON_EMAIL], 'content' => ['body' => '2']],
    ], $this->secret)->assertSuccessful();

    Bus::assertDispatched(RunYakJob::class);
});

it('a Linear prompt on a finished research task creates a research follow-up', function () {
    Queue::fake()->except(ProcessWebhookJob::class);

    $task = YakTask::factory()->success()->create(['mode' => TaskMode::Research, 'pr_url' => null, 'repo' => 'research-repo', 'session_id' => 'sess_research', 'source' => 'linear', 'linear_agent_session_id' => 'sess-r1']);

    postLinearPrompted([
        'type' => 'AgentSessionEvent',
        'action' => 'prompted',
        'organizationId' => TEST_WORKSPACE_ID,
        'agentSession' => ['id' => 'sess-r1'],
        'agentActivity' => ['user' => ['name' => 'Test person', 'email' => TEST_LINEAR_PERSON_EMAIL], 'content' => ['body' => 'and the circuit breaker?']],
    ], $this->secret)->assertSuccessful()->assertWebhookJson(['handled' => 'follow_up']);

    Queue::assertPushed(ResearchFollowUpJob::class, fn (ResearchFollowUpJob $job) => $job->task->parent_task_id === $task->id);
});

it('tells the starter by DM when someone else stops the session', function (): void {
    Queue::fake([SendNotificationJob::class])->except(ProcessWebhookJob::class);
    User::factory()->create(['email' => 'other@example.com']);

    YakTask::factory()->running()->create([
        'source' => 'linear',
        'linear_agent_session_id' => 'sess-stop',
        'context' => json_encode(['linear_creator_id' => 'linear-creator']),
    ]);

    postLinearPrompted([
        'type' => 'AgentSessionEvent',
        'action' => 'prompted',
        'organizationId' => TEST_WORKSPACE_ID,
        'actor' => ['id' => 'linear-other', 'email' => 'other@example.com'],
        'agentSession' => ['id' => 'sess-stop'],
        'agentActivity' => ['signal' => 'stop'],
    ], $this->secret)->assertSuccessful();

    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Cancelled
        && $job->directMessagesOnly === true);
});

it('ends a task held for a co-owner as a withdraw when prompted with a stop signal', function (): void {
    Bus::fake()->except(ProcessWebhookJob::class);
    configureFakeGitHubApp();
    Http::swap(new HttpFactory);
    Http::fake(gitHubTokenFake() + ['*' => Http::response([], 204)]);

    $task = YakTask::factory()->awaitingCoOwner()->create(['source' => 'linear', 'linear_agent_session_id' => 'sess-held', 'branch_name' => 'yak/held']);
    $request = CoOwnerRequest::factory()->create(['task_id' => $task->id]);

    postLinearPrompted([
        'type' => 'AgentSessionEvent',
        'action' => 'prompted',
        'organizationId' => TEST_WORKSPACE_ID,
        'agentSession' => ['id' => 'sess-held'],
        'agentActivity' => ['user' => ['name' => 'Test person', 'email' => TEST_LINEAR_PERSON_EMAIL], 'signal' => 'stop'],
    ], $this->secret)->assertSuccessful();

    expect($request->fresh()->status)->toBe(CoOwnerRequestStatus::Withdrawn)
        ->and($task->fresh()->status)->toBe(TaskStatus::Cancelled);
    Bus::assertDispatched(SendCoOwnerMessagesJob::class, fn ($job) => $job->event === 'resolved');
    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE' && str_contains($request->url(), '/git/refs/heads/yak/held'));
});

it('leaves a held task alone on a stop signal while its approval is in flight', function (): void {
    Bus::fake()->except(ProcessWebhookJob::class);

    $task = YakTask::factory()->awaitingCoOwner()->create(['source' => 'linear', 'linear_agent_session_id' => 'sess-flight']);
    CoOwnerRequest::factory()->create(['task_id' => $task->id, 'status' => CoOwnerRequestStatus::Approved]);

    postLinearPrompted([
        'type' => 'AgentSessionEvent',
        'action' => 'prompted',
        'organizationId' => TEST_WORKSPACE_ID,
        'agentSession' => ['id' => 'sess-flight'],
        'agentActivity' => ['user' => ['name' => 'Test person', 'email' => TEST_LINEAR_PERSON_EMAIL], 'signal' => 'stop'],
    ], $this->secret)->assertSuccessful();

    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingCoOwner);
});

// --- Access to the thread ---

it('refuses a prompt from a person who cannot drive the thread and makes no follow-up', function (): void {
    Bus::fake()->except(ProcessWebhookJob::class);

    $thread = Thread::factory()->private()->create();
    $task = YakTask::factory()->create([
        'thread_id' => $thread->id,
        'source' => 'linear',
        'linear_agent_session_id' => 'sess-private',
        'pr_url' => 'https://github.com/org/repo/pull/10',
    ]);
    linkLinearIssue($task);

    postLinearPrompted([
        'type' => 'AgentSessionEvent',
        'action' => 'prompted',
        'organizationId' => TEST_WORKSPACE_ID,
        'agentSession' => ['id' => 'sess-private'],
        'agentActivity' => ['user' => ['name' => 'Test person', 'email' => TEST_LINEAR_PERSON_EMAIL], 'content' => ['body' => 'also handle empty state']],
    ], $this->secret)->assertSuccessful();

    expect(YakTask::where('parent_task_id', $task->id)->exists())->toBeFalse();
    Http::assertSent(fn ($request): bool => str_contains(json_encode($request->data()), "don't have access"));
    Bus::assertNotDispatched(RunFollowUpJob::class);
});

it('takes a prompt from the owner of a private thread', function (): void {
    Bus::fake()->except(ProcessWebhookJob::class);

    $owner = User::findByEmail(TEST_LINEAR_PERSON_EMAIL);
    $thread = Thread::factory()->private($owner)->create();
    $task = YakTask::factory()->create([
        'thread_id' => $thread->id,
        'source' => 'linear',
        'linear_agent_session_id' => 'sess-owner',
        'pr_url' => 'https://github.com/org/repo/pull/10',
    ]);
    linkLinearIssue($task);

    postLinearPrompted([
        'type' => 'AgentSessionEvent',
        'action' => 'prompted',
        'organizationId' => TEST_WORKSPACE_ID,
        'agentSession' => ['id' => 'sess-owner'],
        'agentActivity' => ['user' => ['name' => 'Test person', 'email' => TEST_LINEAR_PERSON_EMAIL], 'content' => ['body' => 'also handle empty state']],
    ], $this->secret)->assertSuccessful();

    expect(YakTask::where('parent_task_id', $task->id)->exists())->toBeTrue();
});

it('links the starting ticket of a closed thread without a row, so its session keeps working', function (): void {
    Bus::fake()->except(ProcessWebhookJob::class);

    $thread = Thread::factory()->closed()->create();
    $task = YakTask::factory()->create([
        'thread_id' => $thread->id,
        'source' => 'linear',
        'linear_agent_session_id' => 'sess-closed',
        'pr_url' => 'https://github.com/org/repo/pull/10',
        'context' => json_encode(['title' => 'Fix auth', 'linear_issue_id' => 'issue-closed', 'linear_issue_identifier' => 'ENG-9', 'linear_issue_url' => 'https://linear.app/t/issue/ENG-9']),
    ]);

    postLinearPrompted([
        'type' => 'AgentSessionEvent',
        'action' => 'prompted',
        'organizationId' => TEST_WORKSPACE_ID,
        'agentSession' => ['id' => 'sess-closed'],
        'agentActivity' => ['user' => ['name' => 'Test person', 'email' => TEST_LINEAR_PERSON_EMAIL], 'content' => ['body' => 'one more thing']],
    ], $this->secret)->assertSuccessful();

    $row = ThreadLinearIssue::query()->sole();
    expect($row->thread_id)->toBe($thread->id)
        ->and($row->agent_session_id)->toBe('sess-closed')
        ->and($row->origin)->toBe('started_thread');
});
