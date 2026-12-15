<?php

use App\Channels\Slack\InteractivityTracker;
use App\Channels\Slack\SenderPolicy;
use App\Enums\TaskStatus;
use App\Jobs\RunYakJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    InteractivityTracker::reset();
});

/**
 * Build a block_actions interaction payload body as Slack sends it:
 * `payload={json...}` URL-encoded form data.
 */
function buildClarifyButtonBody(int $taskId, string $option, int $optionIndex = 0, ?string $responseUrl = null, ?string $questionId = null): string
{
    $payload = [
        'type' => 'block_actions',
        'user' => ['id' => 'U12345'],
        'actions' => [[
            'action_id' => 'yak_clarify_' . $optionIndex,
            'value' => $questionId === null
                ? $taskId . '|' . $option
                : json_encode(['task' => $taskId, 'question' => $questionId, 'label' => $option]),
        ]],
    ];

    if ($responseUrl !== null) {
        $payload['response_url'] = $responseUrl;
    }

    return 'payload=' . urlencode((string) json_encode($payload));
}

it('rejects requests with an invalid Slack signature', function () {
    enableSlackForInteractive();
    $body = buildClarifyButtonBody(1, 'acme/web');

    $this->call('POST', '/webhooks/slack/interactive', content: $body, server: [
        'HTTP_X-Slack-Request-Timestamp' => (string) time(),
        'HTTP_X-Slack-Signature' => 'v0=invalid',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
    ])->assertForbidden();
});

it('submits the clicked option as the answer to a single pending question', function () {
    $secret = enableSlackForInteractive();
    Queue::fake()->except(ProcessWebhookJob::class);

    $task = YakTask::factory()->withClarificationQuestions([sampleQuestion('scope', ['acme/web', 'acme/api'])->toArray()])->create(['source' => 'slack']);

    $body = buildClarifyButtonBody($task->id, 'acme/web', questionId: 'scope');

    $this->call('POST', '/webhooks/slack/interactive', content: $body,
        server: signSlackInteractivePayload($body, $secret)
    )->assertOk();

    Queue::assertPushed(RunYakJob::class, fn (RunYakJob $job) => $job->task->id === $task->id);
    expect($task->fresh()->clarificationAnswersAwaitingResume()['answers'])->toHaveKey('scope')
        ->and($task->fresh()->clarificationAnswersAwaitingResume()['answers']['scope']['choices'])->toBe(['acme/web']);
});

it('credits the Yak user behind the Slack account that clicked an option', function () {
    $secret = enableSlackForInteractive();
    Queue::fake()->except(ProcessWebhookJob::class);
    $jonas = User::factory()->create(['name' => 'Jonas Lund', 'slack_user_id' => 'U12345']);
    $task = YakTask::factory()->withClarificationQuestions([sampleQuestion('scope', ['acme/web', 'acme/api'])->toArray()])->create(['source' => 'slack']);
    $body = buildClarifyButtonBody($task->id, 'acme/web', questionId: 'scope');

    $this->call('POST', '/webhooks/slack/interactive', content: $body, server: signSlackInteractivePayload($body, $secret))->assertOk();

    expect($task->fresh()->clarificationAnswersAwaitingResume()['answered_by_user_id'])->toBe($jonas->id);
});

it('ignores clarification clicks from guests and Slack Connect users', function (array $user) {
    $secret = enableSlackForInteractive();
    Queue::fake()->except(ProcessWebhookJob::class);
    app()->instance(SenderPolicy::class, new SenderPolicy);
    Http::fake([
        'slack.com/api/auth.test*' => Http::response(['ok' => true, 'team_id' => 'T_WORKSPACE']),
        'slack.com/api/users.info*' => Http::response(['ok' => true, 'user' => array_merge(['id' => 'U12345', 'team_id' => 'T_WORKSPACE'], $user)]),
    ]);

    $task = YakTask::factory()->create([
        'status' => TaskStatus::AwaitingClarification,
        'source' => 'slack',
        'clarification_options' => ['acme/web', 'acme/api'],
    ]);

    $body = buildClarifyButtonBody($task->id, 'acme/web');

    $this->call('POST', '/webhooks/slack/interactive', content: $body,
        server: signSlackInteractivePayload($body, $secret)
    )->assertOk();

    Queue::assertNothingPushed();
    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingClarification);
})->with([
    'Slack Connect user' => [['team_id' => 'T_OTHER_ORG']],
    'guest' => [['is_restricted' => true]],
]);

it('ignores unrecognised action_ids', function () {
    $secret = enableSlackForInteractive();
    Queue::fake()->except(ProcessWebhookJob::class);

    $task = YakTask::factory()->create([
        'status' => TaskStatus::AwaitingClarification,
    ]);

    $payload = json_encode([
        'type' => 'block_actions',
        'user' => ['id' => 'U1'],
        'actions' => [[
            'action_id' => 'some_other_button',
            'value' => $task->id . '|anything',
        ]],
    ]);
    $body = 'payload=' . urlencode($payload);

    $this->call('POST', '/webhooks/slack/interactive', content: $body,
        server: signSlackInteractivePayload($body, $secret)
    )->assertOk();

    Queue::assertNothingPushed();
});

it('ignores interactions for tasks not in AwaitingClarification', function () {
    $secret = enableSlackForInteractive();
    Queue::fake()->except(ProcessWebhookJob::class);

    $task = YakTask::factory()->create([
        'status' => TaskStatus::Running,
    ]);

    $body = buildClarifyButtonBody($task->id, 'acme/web');

    $this->call('POST', '/webhooks/slack/interactive', content: $body,
        server: signSlackInteractivePayload($body, $secret)
    )->assertOk();

    Queue::assertNothingPushed();
});

it('ignores interactions for unknown tasks', function () {
    $secret = enableSlackForInteractive();
    Queue::fake()->except(ProcessWebhookJob::class);

    $body = buildClarifyButtonBody(99999, 'whatever');

    $this->call('POST', '/webhooks/slack/interactive', content: $body,
        server: signSlackInteractivePayload($body, $secret)
    )->assertOk();

    Queue::assertNothingPushed();
});

it('resolves repo and dispatches RunYakJob when a repo-clarification button is clicked', function () {
    $secret = enableSlackForInteractive();
    Queue::fake()->except(ProcessWebhookJob::class);

    Repository::factory()->create(['slug' => 'acme/marketing-site', 'is_active' => true]);

    $task = YakTask::factory()->create([
        'status' => TaskStatus::AwaitingClarification,
        'source' => 'slack',
        'repo' => 'unknown',
        'session_id' => null,
        'clarification_options' => ['acme/marketing-site', 'acme/deployer'],
    ]);

    $body = buildClarifyButtonBody($task->id, 'acme/marketing-site');

    $this->call('POST', '/webhooks/slack/interactive', content: $body,
        server: signSlackInteractivePayload($body, $secret)
    )->assertOk();

    $task->refresh();
    expect($task->repo)->toBe('acme/marketing-site');
    expect($task->status)->toBe(TaskStatus::Pending);

    Queue::assertPushed(RunYakJob::class, fn (RunYakJob $job) => $job->task->id === $task->id);
});

it('replaces the original message via response_url when a click resolves', function () {
    // Without this hook a successful click is visually indistinguishable
    // from one that never reached the server, which made the buttons
    // feel broken when they actually worked.
    $secret = enableSlackForInteractive();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake();

    Repository::factory()->create(['slug' => 'acme/marketing-site', 'is_active' => true]);

    $task = YakTask::factory()->create([
        'status' => TaskStatus::AwaitingClarification,
        'source' => 'slack',
        'repo' => 'unknown',
        'session_id' => null,
        'clarification_options' => ['acme/marketing-site'],
    ]);

    $responseUrl = 'https://hooks.slack.com/actions/T0/123/abc';
    $body = buildClarifyButtonBody($task->id, 'acme/marketing-site', responseUrl: $responseUrl);

    $this->call('POST', '/webhooks/slack/interactive', content: $body,
        server: signSlackInteractivePayload($body, $secret)
    )->assertOk();

    Http::assertSent(function ($request) use ($responseUrl) {
        if ($request->url() !== $responseUrl) {
            return false;
        }

        $data = $request->data();

        return ($data['replace_original'] ?? null) === true
            && str_contains((string) ($data['text'] ?? ''), 'acme/marketing-site');
    });
});

it('records every signed interactive payload for the health check', function () {
    // The Interactivity health check uses received-count to detect the
    // "Slack app has no Request URL configured" failure mode. Any
    // payload that reaches the controller proves the URL is wired up.
    $secret = enableSlackForInteractive();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake();

    $task = YakTask::factory()->create([
        'status' => TaskStatus::AwaitingClarification,
        'source' => 'slack',
        'clarification_options' => ['acme/web'],
    ]);

    $body = buildClarifyButtonBody($task->id, 'acme/web');

    $this->call('POST', '/webhooks/slack/interactive', content: $body,
        server: signSlackInteractivePayload($body, $secret)
    )->assertOk();

    expect(InteractivityTracker::receivedCount())->toBe(1);
});

it('does not record receipt when the signature is invalid', function () {
    enableSlackForInteractive();
    $body = buildClarifyButtonBody(1, 'acme/web');

    $this->call('POST', '/webhooks/slack/interactive', content: $body, server: [
        'HTTP_X-Slack-Request-Timestamp' => (string) time(),
        'HTTP_X-Slack-Signature' => 'v0=invalid',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
    ])->assertForbidden();

    expect(InteractivityTracker::receivedCount())->toBe(0);
});

it('does not ack when repo resolution fails to match an option', function () {
    $secret = enableSlackForInteractive();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake();

    Repository::factory()->create(['slug' => 'acme/marketing-site', 'is_active' => true]);

    $task = YakTask::factory()->create([
        'status' => TaskStatus::AwaitingClarification,
        'source' => 'slack',
        'repo' => 'unknown',
        'session_id' => null,
        // 'acme/totally-different' isn't in the option list so resolve()
        // re-prompts and the task stays in AwaitingClarification.
        'clarification_options' => ['acme/marketing-site'],
    ]);

    $responseUrl = 'https://hooks.slack.com/actions/T0/999/xyz';
    $body = buildClarifyButtonBody($task->id, 'acme/totally-different', responseUrl: $responseUrl);

    $this->call('POST', '/webhooks/slack/interactive', content: $body,
        server: signSlackInteractivePayload($body, $secret)
    )->assertOk();

    // No POST to response_url: the buttons remain so the user can retry.
    Http::assertNotSent(fn ($request) => $request->url() === $responseUrl);
});

it('acks a click that answers the pending question', function () {
    $secret = enableSlackForInteractive();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake();
    $task = YakTask::factory()->withClarificationQuestions([sampleQuestion('scope', ['Small', 'Large'])->toArray()])->create(['source' => 'slack']);
    $body = buildClarifyButtonBody($task->id, 'Large', responseUrl: 'https://hooks.slack.com/actions/T0/1/a', questionId: 'scope');

    $this->call('POST', '/webhooks/slack/interactive', content: $body, server: signSlackInteractivePayload($body, $secret))->assertOk();

    expect($task->fresh()->status)->toBe(TaskStatus::Pending);
    Http::assertSent(fn ($request) => $request->url() === 'https://hooks.slack.com/actions/T0/1/a');
});

it('ignores a button left over from an earlier round', function (?string $questionId) {
    $secret = enableSlackForInteractive();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake();
    $task = YakTask::factory()->withClarificationQuestions([sampleQuestion('database', ['Small', 'Large'])->toArray()])->create(['source' => 'slack']);
    $body = buildClarifyButtonBody($task->id, 'Large', responseUrl: 'https://hooks.slack.com/actions/T0/1/a', questionId: $questionId);

    $this->call('POST', '/webhooks/slack/interactive', content: $body, server: signSlackInteractivePayload($body, $secret))->assertOk();

    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingClarification)
        ->and($task->fresh()->clarificationAnswersAwaitingResume())->toBeNull();
    Queue::assertNotPushed(RunYakJob::class);
    Http::assertNothingSent();
})->with([
    'another question id' => ['scope'],
    'no question id' => [null],
]);
