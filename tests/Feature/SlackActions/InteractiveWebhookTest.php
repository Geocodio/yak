<?php

use App\Channels\Slack\InteractivityTracker;
use App\Channels\Slack\SenderPolicy;
use App\Enums\TaskStatus;
use App\Jobs\ApplyCoOwnerDecisionJob;
use App\Jobs\RunYakJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

const SLACK_ACTIONS_ACK_URL = 'https://hooks.slack.com/actions/T0/123/abc';

beforeEach(function (): void {
    $this->secret = enableSlackForInteractive();
    Queue::fake()->except(ProcessWebhookJob::class);
});

/** Slack answers for the lookups a click makes; the user fields decide what the sender policy sees. */
function slackActionsFakeClickAnswers(array $user = []): void
{
    Http::fake([
        SLACK_ACTIONS_ACK_URL => Http::response('ok'),
        'slack.com/api/auth.test*' => Http::response(['ok' => true, 'team_id' => 'T_WORKSPACE']),
        'slack.com/api/users.info*' => Http::response(['ok' => true, 'user' => ['id' => 'U12345', 'team_id' => 'T_WORKSPACE', 'profile' => [], ...$user]]),
    ]);
}

function slackActionsClickBody(string $actionId, string $value, string $type = 'block_actions'): string
{
    return 'payload=' . urlencode((string) json_encode([
        'type' => $type,
        'user' => ['id' => 'U12345'],
        'response_url' => SLACK_ACTIONS_ACK_URL,
        'actions' => [['action_id' => $actionId, 'value' => $value]],
    ]));
}

function slackActionsPost(string $body, ?array $server = null): TestResponse
{
    return test()->call('POST', '/webhooks/slack/interactive', content: $body, server: $server ?? signSlackInteractivePayload($body, test()->secret));
}

function slackActionsAnswer(YakTask $task, string $label, ?string $questionId = null): void
{
    $value = $questionId === null ? "{$task->id}|{$label}" : (string) json_encode(['task' => $task->id, 'question' => $questionId, 'label' => $label]);

    slackActionsPost(slackActionsClickBody('yak_clarify_0', $value))->assertOk()->assertExactJson(['ok' => true]);
}

function slackActionsQuestionTask(string $questionId = 'scope'): YakTask
{
    return YakTask::factory()->withClarificationQuestions([sampleQuestion($questionId, ['Small', 'Large'])->toArray()])->create(['source' => 'slack']);
}

/** @param list<string> $options */
function slackActionsRepositoryChoice(array $options): YakTask
{
    Repository::factory()->create(['slug' => 'acme/site', 'is_active' => true]);

    return YakTask::factory()->create([
        'status' => TaskStatus::AwaitingClarification, 'source' => 'slack', 'repo' => 'unknown', 'session_id' => null, 'clarification_options' => $options,
    ]);
}

it('refuses a request that Slack did not sign, and does not count it', function (Closure $server): void {
    $task = slackActionsQuestionTask();
    $body = slackActionsClickBody('yak_clarify_0', (string) json_encode(['task' => $task->id, 'question' => 'scope', 'label' => 'Large']));

    slackActionsPost($body, $server($body, $this->secret))->assertForbidden();

    expect(InteractivityTracker::receivedCount())->toBe(0)
        ->and($task->fresh()->status)->toBe(TaskStatus::AwaitingClarification);
    Queue::assertNothingPushed();
})->with([
    'a wrong signature' => fn (string $body, string $secret): array => [...signSlackInteractivePayload($body, $secret), 'HTTP_X-Slack-Signature' => 'v0=invalid'],
    'no signature' => fn (string $body, string $secret): array => ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
    'another secret' => fn (string $body, string $secret): array => signSlackInteractivePayload($body, 'other-secret'),
    'a changed body' => fn (string $body, string $secret): array => signSlackInteractivePayload($body . 'x', $secret),
    'a changed timestamp' => fn (string $body, string $secret): array => [...signSlackInteractivePayload($body, $secret), 'HTTP_X-Slack-Request-Timestamp' => (string) (now()->getTimestamp() + 60)],
]);

it('checks the timestamp of a request', function (): void {
    $body = slackActionsClickBody('yak_coowner_approve', '1');
    $server = signSlackInteractivePayload($body, $this->secret);
    $this->travel(6)->minutes();

    slackActionsPost($body, $server)->assertForbidden();

    expect(InteractivityTracker::receivedCount())->toBe(0);
    Queue::assertNothingPushed();
});

it('does nothing for a click from a guest or from another organization', function (array $user, string $actionId): void {
    app()->instance(SenderPolicy::class, new SenderPolicy);
    slackActionsFakeClickAnswers($user);
    $task = slackActionsQuestionTask();
    $value = $actionId === 'yak_clarify_0' ? (string) json_encode(['task' => $task->id, 'question' => 'scope', 'label' => 'Large']) : '1';

    slackActionsPost(slackActionsClickBody($actionId, $value))->assertOk();

    Queue::assertNothingPushed();
    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingClarification);
})->with([
    'another organization' => [['team_id' => 'T_OTHER_ORG']],
    'a guest' => [['is_restricted' => true]],
])->with(['yak_clarify_0', 'yak_coowner_approve']);

it('answers the pending question once, credits the Yak user and replaces the buttons', function (): void {
    slackActionsFakeClickAnswers();
    $jonas = User::factory()->create(['slack_user_id' => 'U12345']);
    $task = slackActionsQuestionTask();

    slackActionsAnswer($task, 'Large', 'scope');
    slackActionsAnswer($task, 'Large', 'scope');

    $answers = $task->fresh()->clarificationAnswersAwaitingResume();
    expect($task->fresh()->status)->toBe(TaskStatus::Pending)
        ->and($answers['answers']['scope']['choices'])->toBe(['Large'])
        ->and($answers['answered_by_user_id'])->toBe($jonas->id)
        ->and(InteractivityTracker::receivedCount())->toBe(2);
    Queue::assertPushed(RunYakJob::class, 1);
    expect(Http::recorded(fn (Request $sent): bool => $sent->url() === SLACK_ACTIONS_ACK_URL))->toHaveCount(1);
    Http::assertSent(fn (Request $sent): bool => $sent->url() === SLACK_ACTIONS_ACK_URL && $sent['replace_original'] === true && str_contains($sent['text'], 'Large'));
});

it('starts the work in the repository that was clicked and acknowledges it', function (): void {
    slackActionsFakeClickAnswers();
    $task = slackActionsRepositoryChoice(['acme/site', 'acme/deployer']);

    slackActionsAnswer($task, 'acme/site');

    expect($task->fresh())->repo->toBe('acme/site')->status->toBe(TaskStatus::Pending);
    Queue::assertPushed(RunYakJob::class, fn (RunYakJob $job): bool => $job->task->id === $task->id);
    Http::assertSent(fn (Request $sent): bool => $sent->url() === SLACK_ACTIONS_ACK_URL && str_contains($sent['text'], 'acme/site'));
});

it('keeps the buttons when the clicked repository is not one of the options', function (): void {
    slackActionsFakeClickAnswers();
    $task = slackActionsRepositoryChoice(['acme/site']);

    slackActionsAnswer($task, 'acme/totally-different');

    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingClarification);
    Http::assertNotSent(fn (Request $sent): bool => $sent->url() === SLACK_ACTIONS_ACK_URL);
});

it('ignores a button of an earlier round', function (?string $questionId): void {
    $task = slackActionsQuestionTask('database');

    slackActionsAnswer($task, 'Large', $questionId);

    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingClarification)
        ->and($task->fresh()->clarificationAnswersAwaitingResume())->toBeNull();
    Queue::assertNothingPushed();
    Http::assertNothingSent();
})->with(['another question id' => 'scope', 'no question id' => null]);

it('ignores other buttons, other payload types, unknown tasks and tasks that do not wait', function (): void {
    $waiting = slackActionsRepositoryChoice(['acme/site']);
    $running = YakTask::factory()->create(['status' => TaskStatus::Running]);

    foreach ([
        slackActionsClickBody('some_other_button', "{$waiting->id}|acme/site"),
        slackActionsClickBody('yak_clarify_0', "{$waiting->id}|acme/site", 'view_submission'),
        slackActionsClickBody('yak_clarify_0', '99999|acme/site'),
        slackActionsClickBody('yak_clarify_0', "{$running->id}|acme/site"),
    ] as $body) {
        slackActionsPost($body)->assertOk()->assertExactJson(['ok' => true]);
    }

    expect($waiting->fresh()->status)->toBe(TaskStatus::AwaitingClarification);
    Queue::assertNotPushed(RunYakJob::class);
    Queue::assertNotPushed(ApplyCoOwnerDecisionJob::class);
    Http::assertNothingSent();
});

it('takes no answer from somebody who cannot open the repository', function (): void {
    askGitHubWhoOpensRepositories();
    Repository::factory()->create(['slug' => 'acme/api']);
    User::factory()->withGitHub(102, 'priya')->create(['slack_user_id' => 'U12345']);
    $task = slackActionsQuestionTask();
    $task->update(['repo' => 'acme/api']);

    slackActionsAnswer($task, 'Large', 'scope');

    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingClarification)
        ->and($task->fresh()->clarificationAnswersAwaitingResume())->toBeNull();
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});
