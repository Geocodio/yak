<?php

use App\Channels\ChannelRegistry;
use App\Channels\Slack\NotificationDriver as SlackNotificationDriver;
use App\DataTransferObjects\TaskStop;
use App\Enums\NotificationType;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\SendNotificationJob;
use App\Models\LinearOauthConnection;
use App\Models\TelemetryEvent;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Tasks\StopMessage;
use App\Services\Tasks\StopNotifier;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config()->set('yak.channels.slack', ['driver' => 'slack', 'bot_token' => 'xoxb-test', 'signing_secret' => 'secret']);
    config()->set('yak.channels.linear.webhook_secret', 'linear-secret');
    Http::fake([
        'slack.com/api/users.lookupByEmail*' => Http::response(['ok' => true, 'user' => ['id' => 'U_DM']]),
        'slack.com/*' => Http::response(['ok' => true]),
        'api.linear.app/*' => Http::response(['data' => ['agentActivityCreate' => ['success' => true]]]),
    ]);
});

/** @return Collection<int, Request> */
function infraRequestsTo(string $needle): Collection
{
    return Http::recorded()->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => str_contains($request->url(), $needle))
        ->values();
}

/** @return Collection<int, Request> */
function infraDirectMessages(): Collection
{
    return infraRequestsTo('chat.postMessage')->reject(fn (Request $request): bool => isset($request['thread_ts']))->values();
}

function infraSend(YakTask $task, NotificationType $type, string $message = 'Details.', mixed ...$options): void
{
    (new SendNotificationJob($task, $type, $message, ...$options))->handle(app(ChannelRegistry::class));
}

/** @return list<string> the texts of the activities posted on Linear */
function infraLinearActivities(): array
{
    return infraRequestsTo('api.linear.app')->map(fn (Request $request): ?string => $request['variables']['input']['content']['body'] ?? null)->filter()->values()->all();
}

/** A task of the dashboard, started by a person who gets its direct messages. */
function infraStartedTask(array $attributes = []): YakTask
{
    return YakTask::factory()->create([
        'source' => 'dashboard',
        'repo' => 'acme/web',
        'description' => 'Add CSV export',
        'started_by_user_id' => User::factory()->create()->id,
        ...$attributes,
    ]);
}

function infraLinearTask(array $attributes = []): YakTask
{
    LinearOauthConnection::factory()->create();
    $task = infraStartedTask(['source' => 'linear', 'linear_agent_session_id' => 'session-1', 'external_url' => 'https://linear.app/acme/issue/ENG-1', ...$attributes]);
    linkLinearIssue($task);

    return $task;
}

it('sends the starter of a dashboard task a direct message with a fixed headline', function () {
    $starter = User::factory()->create();
    $task = infraStartedTask([
        'status' => TaskStatus::Success,
        'description' => "Fix null postal code in batch geocoder\n\nMore detail.",
        'pr_url' => 'https://github.com/acme/web/pull/9',
        'started_by_user_id' => $starter->id,
        'responsible_user_id' => $starter->id,
    ]);

    infraSend($task, NotificationType::Result, 'PR created: https://github.com/acme/web/pull/9');

    expect(infraDirectMessages())->toHaveCount(1)
        ->and(infraDirectMessages()[0]['channel'])->toBe('U_DM')
        ->and(infraDirectMessages()[0]['text'])->toBe('PR ready: Fix null postal code in batch geocoder');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'api.github.com'));
});

it('names what happened in the headline', function (array $attributes, NotificationType $type, string $headline, bool $isByAnother = false) {
    if (isset($attributes['parent_task_id'])) {
        $attributes['parent_task_id'] = YakTask::factory()->create()->id;
    }
    $task = infraStartedTask($attributes);

    infraSend($task, $type, actingUser: $isByAnother ? User::factory()->create(['name' => 'Other Person']) : null);

    expect(infraDirectMessages()->pluck('text')->all())->toBe([$headline]);
})->with([
    'setup finished' => [['mode' => TaskMode::Setup, 'status' => TaskStatus::Success], NotificationType::Result, 'Setup finished: acme/web'],
    'setup failed' => [['mode' => TaskMode::Setup, 'status' => TaskStatus::Failed], NotificationType::Error, 'Setup failed: acme/web'],
    'video failed' => [['status' => TaskStatus::Success, 'pr_url' => 'https://github.com/acme/web/pull/1'], NotificationType::Error, 'Video failed: Add CSV export'],
    'task failed' => [['status' => TaskStatus::Failed], NotificationType::Error, 'Failed: Add CSV export'],
    'answer ready' => [['status' => TaskStatus::Success, 'pr_url' => null, 'mode' => TaskMode::Research], NotificationType::Result, 'Answer ready: Add CSV export'],
    'needs an answer' => [['status' => TaskStatus::AwaitingClarification], NotificationType::Clarification, 'Yak needs an answer: Add CSV export'],
    'reminder' => [['status' => TaskStatus::AwaitingClarification], NotificationType::Reminder, 'Still waiting for your answer: Add CSV export'],
    'pull request updated' => [['status' => TaskStatus::Success, 'pr_url' => 'https://github.com/acme/web/pull/1', 'parent_task_id' => true], NotificationType::Result, 'PR updated: Add CSV export'],
    'cancelled by another person' => [['status' => TaskStatus::Cancelled], NotificationType::Cancelled, 'Cancelled by Other Person: Add CSV export', true],
]);

it('answers in the Slack thread and mentions who asked, without a direct message', function (NotificationType $type, array $attributes, string $mentions) {
    $task = YakTask::factory()->create(['source' => 'slack', 'slack_channel' => 'C1', 'slack_thread_ts' => '1.1', 'slack_user_id' => 'U_REQUESTER', ...$attributes]);

    infraSend($task, $type);

    assertSlackThreadReply('C1', '1.1', $mentions);
    expect(infraDirectMessages())->toHaveCount(0);
})->with([
    'a question' => [NotificationType::Clarification, [], '<@U_REQUESTER>'],
    'the result of a follow-up' => [NotificationType::Result, ['status' => TaskStatus::Success, 'slack_follow_up_user_id' => 'U_REPLIER'], '<@U_REQUESTER> <@U_REPLIER>'],
]);

it('posts an expired question in the thread without a mention or a direct message', function () {
    $task = infraStartedTask(['source' => 'slack', 'status' => TaskStatus::Expired, 'slack_channel' => 'C3', 'slack_thread_ts' => '3.3', 'slack_user_id' => 'U_REQUESTER']);

    infraSend($task, NotificationType::Expiry, 'Closing this one.');

    assertSlackThreadReply('C3', '3.3');
    Http::assertNotSent(fn (Request $request): bool => str_contains((string) json_encode($request->data()), 'U_REQUESTER'));
    expect(infraDirectMessages())->toHaveCount(0);
});

it('sends only the direct message when the source channel was already told', function () {
    $task = infraLinearTask(['status' => TaskStatus::AwaitingClarification]);

    infraSend($task, NotificationType::Clarification, 'Which repo?', directMessagesOnly: true);

    expect(infraRequestsTo('api.linear.app'))->toHaveCount(0)
        ->and(infraDirectMessages())->toHaveCount(1);
});

it('records each direct message as telemetry', function () {
    infraSend(infraStartedTask(['status' => TaskStatus::Failed]), NotificationType::Error, 'Broke.');

    expect(TelemetryEvent::where('name', 'notification.sent')->sole()->properties)
        ->toMatchArray(['type' => 'error', 'channel' => 'slack_dm']);
});

it('logs a failed direct message and does not repeat the message of the source channel', function () {
    $this->mock(SlackNotificationDriver::class)->shouldReceive('sendDirect')->once()->andThrow(new RuntimeException('Slack down'));
    $warnings = [];
    Event::listen(function (MessageLogged $log) use (&$warnings): void {
        if ($log->level === 'warning') {
            $warnings[] = [$log->message, $log->context['error'] ?? null];
        }
    });
    $task = infraLinearTask(['status' => TaskStatus::Failed]);

    infraSend($task, NotificationType::Error, 'Broke.');

    expect(infraLinearActivities())->toHaveCount(1)
        ->and($warnings)->toBe([['Direct message failed', 'Slack down']]);
});

it('sends a stop word for word, with a message for each destination', function () {
    $task = infraLinearTask();
    $stop = TaskStop::yakSideProblem('boom');

    infraSend($task, NotificationType::Error, $stop->summary, personalize: false, stop: $stop);

    expect(infraLinearActivities())->toBe([StopMessage::forSourceChannel($task, $stop)])
        ->and(infraDirectMessages()[0]['text'])->toBe('Stopped: Add CSV export')
        ->and(json_encode(infraDirectMessages()[0]->data()))->toContain('Reply in the Linear issue to try again');
});

it('records why a task stopped and tells nobody about a task of the system', function () {
    Queue::fake();
    $task = YakTask::factory()->create(['source' => 'system']);

    StopNotifier::notify($task, TaskStop::yakSideProblem('boom'));

    expect($task->fresh()->stop_summary)->toBe('Yak ran into a problem on its side and stopped before finishing.');
    Queue::assertNothingPushed();
});

it('queues one notification that carries the stop', function () {
    Queue::fake();
    $task = YakTask::factory()->create(['source' => 'slack']);
    $stop = TaskStop::yakSideProblem('boom');

    StopNotifier::notify($task, $stop);

    Queue::assertPushed(SendNotificationJob::class, 1);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->stop === $stop && $job->personalize === false);
});

it('tells the new owner of a handed over thread about a cancel, unless they cancelled it', function () {
    $task = infraStartedTask(['status' => TaskStatus::Cancelled]);
    $starter = $task->startedBy;
    $owner = User::factory()->create(['slack_user_id' => 'UOWNER']);
    Thread::query()->findOrFail($task->thread_id)->update(['owner_user_id' => $owner->id, 'former_owner_ids' => [$starter->id]]);

    infraSend($task, NotificationType::Cancelled, actingUser: $owner);
    expect(infraDirectMessages())->toBeEmpty();

    infraSend($task, NotificationType::Cancelled, actingUser: $starter);
    expect(infraDirectMessages())->toHaveCount(1);
});
