<?php

use App\Enums\CoOwnerRequestStatus;
use App\Enums\NotificationType;
use App\Enums\RepositoryPermission;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\ResearchFollowUpJob;
use App\Jobs\RunFollowUpJob;
use App\Jobs\RunYakJob;
use App\Jobs\SendCoOwnerMessagesJob;
use App\Jobs\SendNotificationJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\CoOwnerRequest;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClarificationMessage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    $this->secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]])]);
});

/**
 * A prompt in the agent session `sess-1`, written by the test person unless the activity or `$extra` say otherwise.
 *
 * @param  array<string, mixed>  $activity
 * @param  array<string, mixed>  $extra
 */
function linearchannelPrompt(array $activity, array $extra = []): TestResponse
{
    return postLinearWebhook((string) json_encode([
        'type' => 'AgentSessionEvent',
        'action' => 'prompted',
        'organizationId' => TEST_WORKSPACE_ID,
        'agentSession' => ['id' => 'sess-1'],
        'agentActivity' => ['user' => ['name' => 'Priya Nair', 'email' => TEST_LINEAR_PERSON_EMAIL], ...$activity],
        ...$extra,
    ]), test()->secret)->assertSuccessful();
}

/** @param  array<string, mixed>  $attributes */
function linearchannelSessionTask(array $attributes = [], ?Closure $state = null): YakTask
{
    $factory = YakTask::factory();

    return ($state === null ? $factory : $state($factory))->create(['source' => 'linear', 'linear_agent_session_id' => 'sess-1', ...$attributes]);
}

/** @return list<array{type: string, body?: string}> */
function linearchannelAnswers(): array
{
    return Http::recorded()
        ->map(fn (array $pair): array => $pair[0]->data()['variables']['input']['content'] ?? [])
        ->filter()->values()->all();
}

it('refuses a prompt from a writer without a Yak account, whoever started the session', function () {
    linearchannelSessionTask(['status' => TaskStatus::Running]);

    linearchannelPrompt(['user' => ['email' => 'stranger@example.com'], 'body' => 'do this'], [
        'agentSession' => ['id' => 'sess-1', 'creator' => ['email' => TEST_LINEAR_PERSON_EMAIL]],
    ])->assertWebhookJson(['skipped' => 'person has no yak account']);

    expect(PendingSteeringMessage::count())->toBe(0);
    Queue::assertNothingPushed();
    expect(linearchannelAnswers())->toHaveCount(1)
        ->and(linearchannelAnswers()[0]['body'])->toContain('Sign in to Yak once');
});

it('reads the writer from the actor when the activity names no user', function () {
    linearchannelSessionTask(['status' => TaskStatus::Running]);

    linearchannelPrompt(['user' => null, 'body' => 'x'], ['actor' => ['email' => TEST_LINEAR_PERSON_EMAIL]])->assertWebhookJson(['handled' => 'steering']);
});

it('closes a session that it has no task for with one response', function () {
    linearchannelPrompt(['body' => 'hello?']);

    expect(array_column(linearchannelAnswers(), 'type'))->toBe(['response'])
        ->and(linearchannelAnswers()[0]['body'])->toContain("can't find the task");
    Queue::assertNothingPushed();
});

it('does nothing for a prompt without a session id', function () {
    linearchannelSessionTask(['linear_agent_session_id' => '', 'status' => TaskStatus::Running]);

    linearchannelPrompt(['body' => 'x'], ['agentSession' => []]);

    expect(PendingSteeringMessage::count())->toBe(0);
    Http::assertNothingSent();
});

it('follows up on an open pull request in the name of the writer', function (array $activity) {
    $task = linearchannelSessionTask(['pr_url' => 'https://github.com/org/repo/pull/10']);

    linearchannelPrompt($activity)->assertWebhookJson(['handled' => 'follow_up']);

    $followUp = YakTask::where('parent_task_id', $task->id)->sole();
    expect($followUp->author_name)->toBe('Priya Nair')
        ->and($followUp->description)->toBe('also handle empty state');
    Queue::assertPushed(RunFollowUpJob::class);
    expect(linearchannelAnswers()[0]['type'])->toBe('thought');
})->with([
    'a nested body' => [['content' => ['body' => 'also handle empty state']]],
    'a flat body' => [['body' => 'also handle empty state']],
]);

it('follows up on the newest task of the thread that owns the session', function () {
    $root = linearchannelSessionTask(['pr_url' => 'https://github.com/org/repo/pull/10']);
    linkLinearIssue($root);
    $head = YakTask::factory()->create(['thread_id' => $root->thread_id, 'parent_task_id' => $root->id, 'source' => 'slack', 'linear_agent_session_id' => null, 'pr_url' => 'https://github.com/org/repo/pull/10']);

    linearchannelPrompt(['body' => 'more']);

    expect(YakTask::where('parent_task_id', $head->id)->exists())->toBeTrue();
});

it('links the starting ticket of a closed thread that has no link yet', function () {
    $thread = Thread::factory()->closed()->create();
    linearchannelSessionTask([
        'thread_id' => $thread->id,
        'pr_url' => 'https://github.com/org/repo/pull/10',
        'context' => json_encode(['title' => 'Fix auth', 'linear_issue_id' => 'issue-closed', 'linear_issue_identifier' => 'ENG-9', 'linear_issue_url' => 'https://linear.app/t/issue/ENG-9']),
    ]);

    linearchannelPrompt(['body' => 'one more thing']);

    expect(ThreadLinearIssue::query()->sole()->only(['thread_id', 'agent_session_id', 'origin']))
        ->toBe(['thread_id' => $thread->id, 'agent_session_id' => 'sess-1', 'origin' => 'started_thread']);
});

it('takes a prompt for a private thread from its owner only', function (bool $isOwner, array $activity) {
    $owner = User::findByEmail(TEST_LINEAR_PERSON_EMAIL);
    $thread = Thread::factory()->private($isOwner ? $owner : null)->create();
    $task = linearchannelSessionTask(['thread_id' => $thread->id, 'status' => TaskStatus::Success, 'pr_url' => 'https://github.com/org/repo/pull/10']);
    linkLinearIssue($task);

    $response = linearchannelPrompt($activity);

    if ($isOwner) {
        expect(YakTask::where('parent_task_id', $task->id)->exists())->toBeTrue();

        return;
    }

    $response->assertWebhookJson(['skipped' => 'no thread access']);
    expect(YakTask::where('parent_task_id', $task->id)->exists())->toBeFalse()
        ->and(array_column(linearchannelAnswers(), 'type'))->toBe(['response'])
        ->and(linearchannelAnswers()[0]['body'])->toContain("don't have access");
    Queue::assertNotPushed(RunFollowUpJob::class);
})->with([
    'the owner' => [true, ['body' => 'also handle empty state']],
    'somebody else' => [false, ['body' => 'also handle empty state']],
]);

it('takes no steer and no stop from a person who cannot open the repository', function (array $activity) {
    askGitHubWhoOpensRepositories();
    $repository = Repository::factory()->create(['slug' => 'acme/site', 'github_full_name' => 'acme/site']);
    letOpen($repository, RepositoryPermission::Write, User::factory()->withGitHub(102, 'other')->create());
    $task = linearchannelSessionTask(['repo' => 'acme/site', 'status' => TaskStatus::Running]);
    linkLinearIssue($task);
    $task->thread->update(['repo' => 'acme/site']);

    linearchannelPrompt($activity)->assertWebhookJson(['skipped' => 'no thread access']);

    expect(PendingSteeringMessage::count())->toBe(0)
        ->and(YakTask::withoutGlobalScopes()->find($task->id)->status)->toBe(TaskStatus::Running);
})->with([
    'a steer' => [['body' => 'also add a test']],
    'a stop' => [['signal' => 'stop']],
]);

it('cancels the work on a stop signal and starts no follow-up', function (TaskStatus $status) {
    $task = linearchannelSessionTask(['status' => $status, 'pr_url' => 'https://github.com/org/repo/pull/10']);

    linearchannelPrompt(['signal' => 'stop'])->assertWebhookJson(['handled' => 'stop']);

    expect($task->fresh()->status)->toBe(TaskStatus::Cancelled)
        ->and($task->fresh()->completed_at)->not->toBeNull()
        ->and(YakTask::where('parent_task_id', $task->id)->exists())->toBeFalse()
        ->and(linearchannelAnswers()[1])->toBe(['type' => 'response', 'body' => 'Stopped.']);
    Queue::assertNotPushed(RunFollowUpJob::class);
})->with([TaskStatus::Pending, TaskStatus::Running, TaskStatus::AwaitingCi, TaskStatus::AwaitingClarification, TaskStatus::Retrying]);

it('leaves a finished task finished on a stop signal', function () {
    $task = linearchannelSessionTask(['status' => TaskStatus::Success]);

    linearchannelPrompt(['signal' => 'stop'])->assertWebhookJson(['handled' => 'stop']);

    expect($task->fresh()->status)->toBe(TaskStatus::Success);
});

it('tells the starter by direct message when somebody else stops the session', function (string $actorId, int $messages) {
    linearchannelSessionTask(['status' => TaskStatus::Running, 'context' => json_encode(['linear_creator_id' => 'linear-creator'])]);

    linearchannelPrompt(['signal' => 'stop', 'user' => ['id' => $actorId, 'email' => TEST_LINEAR_PERSON_EMAIL]]);

    Queue::assertPushed(SendNotificationJob::class, $messages);
    if ($messages === 1) {
        Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Cancelled && $job->directMessagesOnly);
    }
})->with([
    'somebody else' => ['linear-other', 1],
    'the starter' => ['linear-creator', 0],
]);

it('withdraws a change held for a co-owner on a stop signal', function () {
    configureFakeGitHubApp();
    Http::fake(gitHubTokenFake() + ['api.github.com/repos/*' => Http::response([], 204)]);
    $task = linearchannelSessionTask(['branch_name' => 'yak/held'], fn ($factory) => $factory->awaitingCoOwner());
    $request = CoOwnerRequest::factory()->create(['task_id' => $task->id]);

    linearchannelPrompt(['signal' => 'stop']);

    expect($request->fresh()->status)->toBe(CoOwnerRequestStatus::Withdrawn)
        ->and($task->fresh()->status)->toBe(TaskStatus::Cancelled);
    Queue::assertPushed(SendCoOwnerMessagesJob::class, fn ($job) => $job->event === 'resolved');
    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE' && str_contains($request->url(), '/git/refs/heads/yak/held'));
});

it('leaves a held change alone on a stop signal while its approval is in flight', function () {
    $task = linearchannelSessionTask(state: fn ($factory) => $factory->awaitingCoOwner());
    CoOwnerRequest::factory()->create(['task_id' => $task->id, 'status' => CoOwnerRequestStatus::Approved]);

    linearchannelPrompt(['signal' => 'stop']);

    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingCoOwner);
});

it('answers the single pending question with the reply', function () {
    $task = linearchannelSessionTask(state: fn ($factory) => $factory->withClarificationQuestions([sampleQuestion('scope', ['Small', 'Large'])->toArray()]));

    linearchannelPrompt(['content' => ['body' => 'Here is my clarification']])->assertWebhookJson(['handled' => 'clarification_reply']);

    expect($task->fresh()->clarificationAnswersAwaitingResume()['answers']['scope']['other'])->toBe('Here is my clarification');
    Queue::assertPushed(RunYakJob::class);
    Queue::assertNotPushed(RunFollowUpJob::class);
});

it('links to the form when several questions are pending', function () {
    $task = linearchannelSessionTask(state: fn ($factory) => $factory->withClarificationQuestions());

    linearchannelPrompt(['body' => 'Small'])->assertWebhookJson(['handled' => 'clarification_form_link']);

    expect(linearchannelAnswers()[1])->toBe(['type' => 'elicitation', 'body' => ClarificationMessage::pointToForm($task->fresh())]);
    Queue::assertNotPushed(RunYakJob::class);
    Queue::assertNotPushed(RunFollowUpJob::class);
});

it('takes the repository pick from a reply, or lists the options again', function (string $reply, string $repository) {
    Repository::factory()->create(['slug' => 'acme/api']);
    Repository::factory()->create(['slug' => 'acme/billing']);
    $task = linearchannelSessionTask([
        'repo' => 'unknown', 'session_id' => null, 'status' => TaskStatus::AwaitingClarification,
        'clarification_options' => ['acme/api', 'acme/billing'], 'clarification_expires_at' => now()->addDays(3),
    ]);

    linearchannelPrompt(['body' => $reply])->assertWebhookJson(['handled' => 'repo_clarification_reply']);

    expect($task->fresh()->repo)->toBe($repository);
    if ($repository === 'unknown') {
        Queue::assertNotPushed(RunYakJob::class);
        Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Clarification
            && str_contains($job->message, "1. acme/api\n2. acme/billing"));

        return;
    }

    expect($task->fresh()->status)->toBe(TaskStatus::Pending);
    Queue::assertPushed(RunYakJob::class);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Progress
        && $job->message === 'Working in acme/billing now.'
        && $job->personalize === false);
})->with([
    'a number' => ['2', 'acme/billing'],
    'no such option' => ['7', 'unknown'],
]);

it('takes no repository pick from a person who cannot open it', function () {
    askGitHubWhoOpensRepositories();
    $jane = User::findByEmail(TEST_LINEAR_PERSON_EMAIL);
    foreach (['acme/api', 'acme/site'] as $name) {
        $repository = Repository::factory()->create(['slug' => $name, 'github_full_name' => $name]);
        letOpen($repository, RepositoryPermission::Write, $name === 'acme/api' ? $jane : User::factory()->withGitHub(102, 'other')->create());
    }
    $task = linearchannelSessionTask([
        'repo' => 'unknown', 'status' => TaskStatus::AwaitingClarification, 'session_id' => null,
        'clarification_options' => ['acme/api', 'acme/site'], 'clarification_expires_at' => now()->addDay(),
    ]);
    linkLinearIssue($task);

    linearchannelPrompt(['body' => 'acme/site']);

    expect($task->fresh()->repo)->toBe('unknown')->and($task->fresh()->status)->toBe(TaskStatus::AwaitingClarification);

    linearchannelPrompt(['body' => 'acme/api']);

    expect($task->fresh()->repo)->toBe('acme/api');
});

it('follows up on finished research with a research run', function () {
    $task = linearchannelSessionTask(['mode' => TaskMode::Research, 'pr_url' => null, 'repo' => 'research-repo', 'session_id' => 'sess_research'], fn ($factory) => $factory->success());

    linearchannelPrompt(['body' => 'and the circuit breaker?'])->assertWebhookJson(['handled' => 'follow_up']);

    Queue::assertPushed(ResearchFollowUpJob::class, fn (ResearchFollowUpJob $job) => $job->task->parent_task_id === $task->id);
});

it('queues a reply during a run as a steer from the writer', function (TaskStatus $status) {
    $task = linearchannelSessionTask([
        'status' => $status, 'pr_url' => null, 'external_url' => 'https://linear.app/acme/issue/ENG-42',
        'context' => json_encode(['title' => 'Fix the importer', 'linear_issue_identifier' => 'ENG-42']),
    ]);

    linearchannelPrompt(['body' => 'use the existing helper'])->assertWebhookJson(['handled' => 'steering']);

    $steer = PendingSteeringMessage::query()->sole();
    expect($steer->only(['root_task_id', 'source', 'text', 'author_user_id']))->toBe([
        'root_task_id' => $task->id, 'source' => 'linear', 'text' => 'use the existing helper', 'author_user_id' => User::findByEmail(TEST_LINEAR_PERSON_EMAIL)->id,
    ])->and($steer->channel_card)->toMatchArray(['channel' => 'linear', 'reference' => 'ENG-42', 'title' => 'Fix the importer', 'url' => 'https://linear.app/acme/issue/ENG-42']);
    expect(array_column(linearchannelAnswers(), 'type'))->toBe(['thought']);
    Queue::assertNotPushed(RunFollowUpJob::class);
})->with([TaskStatus::Running, TaskStatus::AwaitingCi, TaskStatus::Retrying]);

it('retries a failed task without a pull request with the reply', function () {
    Repository::factory()->create(['slug' => 'acme/widgets', 'is_active' => true]);
    linearchannelSessionTask(['repo' => 'acme/widgets', 'status' => TaskStatus::Failed, 'pr_url' => null]);

    linearchannelPrompt(['body' => 'try the other approach'])->assertWebhookJson(['handled' => 'stopped_task_reply']);

    Queue::assertPushed(RunYakJob::class);
    expect(linearchannelAnswers()[1]['body'])->toContain('Trying again with your note.');
});

it('declines politely when the pull request is already merged', function () {
    linearchannelSessionTask(state: fn ($factory) => $factory->merged());

    linearchannelPrompt(['body' => 'can you also fix the footer'])->assertWebhookJson(['skipped' => 'pr_closed']);

    expect(linearchannelAnswers()[1]['body'])->toContain('already merged or closed')
        ->and(YakTask::whereNotNull('parent_task_id')->exists())->toBeFalse();
    Queue::assertNotPushed(RunFollowUpJob::class);
});
