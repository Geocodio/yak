<?php

use App\Channels\ChannelRegistry;
use App\Channels\GitHub\NotificationDriver as GitHubNotificationDriver;
use App\Channels\Linear\NotificationDriver as LinearNotificationDriver;
use App\Channels\Slack\NotificationDriver as SlackNotificationDriver;
use App\Enums\NotificationType;
use App\Jobs\SendNotificationJob;
use App\Models\GitHubInstallationToken;
use App\Models\LinearOauthConnection;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::fake([
        'slack.com/*' => Http::response(['ok' => true]),
        'api.linear.app/*' => Http::response(['data' => ['success' => true]]),
        'api.github.com/*' => Http::response(['id' => 1]),
    ]);
    config()->set('yak.channels.slack', ['driver' => 'slack', 'bot_token' => 'xoxb-test', 'signing_secret' => 'test-secret']);
});

function driverSlackTask(array $attributes = []): YakTask
{
    return YakTask::factory()->create([
        'source' => 'slack',
        'slack_channel' => 'C_DRIVER',
        'slack_thread_ts' => '1111.1111',
        ...$attributes,
    ]);
}

/**
 * The requests that one send made, by the Slack method they called.
 *
 * @return array<string, Request>
 */
function driverSlackSend(YakTask $task, NotificationType $type, string $message): array
{
    $before = Http::recorded()->count();
    (new SlackNotificationDriver)->send($task, $type, $message);

    return Http::recorded()->slice($before)->mapWithKeys(fn (array $pair): array => [basename($pair[0]->url()) => $pair[0]])->all();
}

it('Slack: each type posts to the thread with a dashboard link, its own reaction, and a mention only when a person is needed', function () {
    $task = driverSlackTask(['slack_message_ts' => '1111.0000', 'slack_user_id' => 'U1234567']);
    $link = '/threads/' . $task->thread()->first()->public_id;
    $mentioned = ['clarification', 'held-step', 'result', 'error', 'reminder', 'cancelled'];
    $reactions = ['acknowledgment' => 'eyes', 'progress' => 'construction', 'result' => 'white_check_mark', 'error' => 'x', 'expiry' => 'x'];

    foreach (NotificationType::cases() as $type) {
        $sent = driverSlackSend($task, $type, 'the message');
        $post = $sent['chat.postMessage'];

        expect($post['channel'])->toBe('C_DRIVER')
            ->and($post['thread_ts'])->toBe('1111.1111')
            ->and($post['text'])->toContain('the message')
            ->and(str_contains($post['text'], '<@U1234567>'))->toBe(in_array($type->value, $mentioned, true), $type->value)
            ->and(json_encode($post['blocks'], JSON_UNESCAPED_SLASHES))->toContain($link)
            ->and(isset($sent['reactions.add']) ? $sent['reactions.add']->data() : null)->toBe(isset($reactions[$type->value])
                ? ['channel' => 'C_DRIVER', 'timestamp' => '1111.0000', 'name' => $reactions[$type->value]]
                : null, $type->value);
    }
});

it('Slack: mentions the requester and a different follow-up replier once each', function (?string $requester, ?string $replier, string $text) {
    $sent = driverSlackSend(driverSlackTask(['slack_user_id' => $requester, 'slack_follow_up_user_id' => $replier]), NotificationType::Result, 'Pushed the rename.');

    expect($sent['chat.postMessage']['text'])->toBe($text)
        ->and($sent)->not->toHaveKey('reactions.add');
})->with([
    'two people' => ['U_ONE', 'U_TWO', '<@U_ONE> <@U_TWO> Pushed the rename.'],
    'the same person' => ['U_ONE', 'U_ONE', '<@U_ONE> Pushed the rename.'],
    'nobody known' => [null, null, 'Pushed the rename.'],
]);

it('Slack: introduces itself on the first acknowledgment of a person only', function () {
    $task = driverSlackTask(['slack_user_id' => 'UFIRSTTIMER']);
    $blocks = fn (NotificationType $type, YakTask $to): string => (string) json_encode(driverSlackSend($to, $type, 'msg')['chat.postMessage']['blocks']);

    expect($blocks(NotificationType::Progress, $task))->not->toContain('First time seeing me')
        ->and($blocks(NotificationType::Acknowledgment, $task))->toContain('First time seeing me')
        ->and($blocks(NotificationType::Acknowledgment, driverSlackTask(['slack_user_id' => 'UFIRSTTIMER', 'slack_thread_ts' => '2.2'])))->not->toContain('First time seeing me');
});

it('Linear: posts the message as an activity without a duplicate dashboard link, and moves the issue only on a result', function (NotificationType $type, ?string $doneState, bool $movesIssue) {
    LinearOauthConnection::factory()->create();
    config()->set('yak.channels.linear.done_state_id', $doneState);
    config()->set('yak.channels.linear.cancelled_state_id', 'cancelled-state');
    $task = YakTask::factory()->create(['source' => 'linear', 'linear_agent_session_id' => 'session-one']);
    linkLinearIssue($task);

    (new LinearNotificationDriver)->send($task, $type, 'PR: https://github.com/org/repo/pull/99');

    assertLinearActivity('PR: https://github.com/org/repo/pull/99');
    Http::assertNotSent(fn (Request $request): bool => str_contains((string) ($request['variables']['input']['content']['body'] ?? ''), 'View on Dashboard'));

    if ($movesIssue) {
        assertLinearStateUpdate($doneState);
    } else {
        Http::assertNotSent(fn (Request $request): bool => str_contains($request['query'] ?? '', 'issueUpdate'));
    }
})->with([
    'acknowledgment' => [NotificationType::Acknowledgment, 'done-state-123', false],
    'result' => [NotificationType::Result, 'done-state-123', true],
    'result without a done state' => [NotificationType::Result, null, false],
    'expiry' => [NotificationType::Expiry, 'done-state-123', false],
    'cancel' => [NotificationType::Cancelled, 'done-state-123', false],
]);

it('Linear: the activity type decides what the session waits for', function () {
    $types = collect(NotificationType::cases())->mapWithKeys(fn (NotificationType $type): array => [$type->value => (new LinearNotificationDriver)->activityTypeFor($type)])->all();

    expect($types)->toMatchArray([
        'acknowledgment' => 'thought', 'progress' => 'thought', 'result' => 'response', 'cancelled' => 'response',
        'error' => 'error', 'expiry' => 'error', 'clarification' => 'elicitation', 'held-step' => 'elicitation', 'reminder' => 'elicitation',
    ]);
});

function driverGitHubInstallation(): void
{
    config()->set('yak.channels.github.installation_id', 12345);
    GitHubInstallationToken::factory()->create(['installation_id' => 12345, 'token' => 'ghs_test_token', 'expires_at' => now()->addHour()]);
}

it('GitHub: comments on the pull request with the message and the dashboard link', function () {
    driverGitHubInstallation();
    $task = YakTask::factory()->create([
        'source' => 'sentry',
        'repo' => Repository::factory()->create(['slug' => 'org/my-repo'])->slug,
        'pr_url' => 'https://github.com/org/my-repo/pull/42',
    ]);

    app(GitHubNotificationDriver::class)->send($task, NotificationType::Result, 'Fix applied and tests pass.');

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'repos/org/my-repo/issues/42/comments')
        && str_contains($request['body'], 'Fix applied and tests pass.')
        && str_contains($request['body'], '/threads/' . $task->thread()->first()->public_id));
});

it('GitHub: says nothing without a pull request', function () {
    driverGitHubInstallation();

    app(GitHubNotificationDriver::class)->send(YakTask::factory()->create(['source' => 'sentry', 'pr_url' => null]), NotificationType::Result, 'should not send');

    Http::assertNothingSent();
});

it('SendNotificationJob routes to the driver of the source channel', function () {
    config()->set('yak.channels.linear', ['driver' => 'linear', 'webhook_secret' => 'test-secret']);
    LinearOauthConnection::factory()->create();
    $slack = driverSlackTask();
    $linear = YakTask::factory()->create(['source' => 'linear', 'linear_agent_session_id' => 'session-job']);
    linkLinearIssue($linear);

    app()->call([new SendNotificationJob($slack, NotificationType::Progress, 'fix pushed, waiting on CI'), 'handle']);
    app()->call([new SendNotificationJob($linear, NotificationType::Acknowledgment, 'On it.'), 'handle']);

    // The personality fallback puts the message into its own sentence.
    assertSlackThreadReply('C_DRIVER', '1111.1111', 'fix pushed, waiting on CI');
    assertLinearActivity('On it — On it.');
});

it('SendNotificationJob never falls back to a pull request comment', function (string $source, string $slackToken, ?string $prUrl) {
    driverGitHubInstallation();
    config()->set('yak.channels.slack.bot_token', $slackToken);
    $task = YakTask::factory()->create(['source' => $source, 'repo' => 'org/repo', 'pr_url' => $prUrl]);

    app()->call([new SendNotificationJob($task, NotificationType::Result, 'Fix applied'), 'handle']);

    Http::assertNothingSent();
})->with([
    'Slack is off' => ['slack', '', 'https://github.com/org/repo/pull/55'],
    'Slack is off and there is no pull request' => ['slack', '', null],
    'a source without a driver' => ['sentry', 'xoxb-test', 'https://github.com/org/repo/pull/7'],
]);

it('SendNotificationJob tells the starter nothing about their own cancel', function () {
    $starter = User::factory()->create();
    $task = driverSlackTask(['started_by_user_id' => $starter->id]);

    (new SendNotificationJob($task, NotificationType::Cancelled, 'Cancelled.', actingUser: $starter))->handle(app(ChannelRegistry::class));

    Http::assertNothingSent();
});
