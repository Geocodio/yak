<?php

use App\Channels\Slack\SenderPolicy;
use App\Jobs\RunYakJob;
use App\Models\Repository;
use App\Models\YakTask;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/helpers.php';

beforeEach(fn () => slackIntakeBoot());

/** The real sender policy: the workspace is T_HOME, and users not listed are full members of it. */
function slackDoorPolicy(array $users = []): void
{
    app()->instance(SenderPolicy::class, new SenderPolicy);

    slackIntakeHttp([
        'slack.com/api/auth.test*' => Http::response(['ok' => true, 'team_id' => 'T_HOME', 'user_id' => 'U_BOT_ID']),
        'slack.com/api/users.info*' => fn (Request $request) => Http::response(['ok' => true, 'user' => [
            'team_id' => 'T_HOME', 'is_restricted' => false, 'is_ultra_restricted' => false, 'deleted' => false,
            ...$users[(string) $request['user']] ?? [],
        ]]),
    ]);
}

it('refuses a request that Slack did not sign and starts nothing', function (Closure $forge) {
    $body = slackIntakeEvent('fix the login bug');
    $signed = signSlackPayload($body, SLACK_INTAKE_SECRET);
    [$sent, $timestamp, $signature] = $forge($body, $signed);

    $this->call('POST', '/webhooks/slack', content: $sent, server: array_filter([
        'HTTP_X-Slack-Request-Timestamp' => $timestamp,
        'HTTP_X-Slack-Signature' => $signature,
        'CONTENT_TYPE' => 'application/json',
    ]))->assertForbidden();

    expect(YakTask::count())->toBe(0);
    Queue::assertNothingPushed();
})->with([
    'a made up signature' => [fn (string $body, array $signed) => [$body, $signed['X-Slack-Request-Timestamp'], 'v0=invalid']],
    'no signature' => [fn (string $body, array $signed) => [$body, null, null]],
    'another secret' => [fn (string $body, array $signed) => [$body, $signed['X-Slack-Request-Timestamp'], signSlackPayload($body, 'other-secret', $signed['X-Slack-Request-Timestamp'])['X-Slack-Signature']]],
    'a changed body' => [fn (string $body, array $signed) => [str_replace('login', 'logout', $body), $signed['X-Slack-Request-Timestamp'], $signed['X-Slack-Signature']]],
    'a changed timestamp' => [fn (string $body, array $signed) => [$body, (string) ($signed['X-Slack-Request-Timestamp'] + 1), $signed['X-Slack-Signature']]],
]);

it('checks the timestamp of a request', function (int $offset, int $status) {
    $this->freezeSecond();
    $body = (string) json_encode(['type' => 'url_verification', 'challenge' => 'challenge_token']);
    $signed = signSlackPayload($body, SLACK_INTAKE_SECRET, (string) (now()->getTimestamp() + $offset));

    $this->call('POST', '/webhooks/slack', content: $body, server: [
        'HTTP_X-Slack-Request-Timestamp' => $signed['X-Slack-Request-Timestamp'],
        'HTTP_X-Slack-Signature' => $signed['X-Slack-Signature'],
        'CONTENT_TYPE' => 'application/json',
    ])->assertStatus($status);
})->with([[-301, 403], [-300, 200], [300, 200], [301, 403]]);

it('answers the URL verification challenge', function () {
    slackIntakePost((string) json_encode(['type' => 'url_verification', 'challenge' => 'challenge_token']))
        ->assertSuccessful()->assertJson(['challenge' => 'challenge_token']);
});

it('takes a redelivered event once', function () {
    slackIntakeHttp();
    Repository::factory()->default()->create();
    $body = slackIntakeEvent('fix the login bug');

    slackIntakePost($body)->assertSuccessful();
    slackIntakePost($body)->assertSuccessful()->assertJson(['skipped' => 'duplicate']);
    slackIntakePost($body)->assertSuccessful()->assertJson(['skipped' => 'duplicate']);

    expect(YakTask::count())->toBe(1);
    Queue::assertPushed(RunYakJob::class, 1);
});

it('ignores what a bot writes, so that Yak does not answer itself', function (array $event) {
    slackIntakeTask(['status' => 'success', 'pr_url' => 'https://github.com/acme/web/pull/9']);

    slackIntakePost(slackIntakeEvent('do something', $event))->assertSuccessful()->assertJson(['skipped' => 'bot_message']);
    slackIntakeReply('bot reply', $event)->assertSuccessful()->assertJson(['skipped' => 'bot_message']);

    expect(YakTask::count())->toBe(1);
    Queue::assertNothingPushed();
})->with([
    'a bot id' => [['bot_id' => 'B_BOT']],
    'the bot message subtype' => [['subtype' => 'bot_message']],
]);

it('ignores guests, people of other organizations and deactivated accounts on every path', function (array $user) {
    slackDoorPolicy(['U_REPLY_USER' => $user]);
    Repository::factory()->default()->create();
    slackIntakeTask(['status' => 'awaiting_clarification']);
    $as = ['user' => 'U_REPLY_USER'];

    foreach ([
        slackIntakeEvent('fix the login bug', $as),
        slackIntakeDirect('fix the login bug', $as),
        slackThreadReplyPayload('Option A', 'C123', '111.222'),
        (string) json_encode(['type' => 'event_callback', 'event' => ['type' => 'app_home_opened', 'tab' => 'home', ...$as]]),
    ] as $body) {
        slackIntakePost($body)->assertSuccessful()->assertWebhookJson(['skipped' => 'not_workspace_member']);
    }

    expect(YakTask::count())->toBe(1)->and(slackIntakeSent('chat.postMessage'))->toBe([]);
    Queue::assertNothingPushed();
})->with([
    'a Slack Connect user' => [['team_id' => 'T_OTHER']],
    'a multi channel guest' => [['is_restricted' => true]],
    'a single channel guest' => [['is_ultra_restricted' => true]],
    'a deactivated account' => [['deleted' => true]],
]);

it('rejects a sender whose payload names another organization', function (string $field) {
    slackDoorPolicy();

    slackIntakePost(slackIntakeEvent('fix the login bug', [$field => 'T_OTHER']))->assertWebhookJson(['skipped' => 'not_workspace_member']);

    expect(YakTask::count())->toBe(0);
})->with(['team', 'user_team', 'source_team']);

it('treats a sender that Slack cannot look up as an outsider', function () {
    app()->instance(SenderPolicy::class, new SenderPolicy);
    slackIntakeHttp(['slack.com/api/*' => Http::response(['ok' => false, 'error' => 'ratelimited'])]);

    slackIntakePost(slackIntakeEvent('fix the login bug'))->assertWebhookJson(['skipped' => 'not_workspace_member']);

    expect(YakTask::count())->toBe(0);
});

it('lets a full member of the workspace ask for work', function () {
    slackDoorPolicy();
    Repository::factory()->default()->create();

    slackIntakePost(slackIntakeEvent('fix the login bug', ['team' => 'T_HOME']))->assertSuccessful();

    expect(YakTask::count())->toBe(1);
});

it('finds its own Slack user id when only the workspace id is cached', function () {
    Cache::forever('slack-workspace-team-id', 'T_ACME');
    slackIntakeHttp(['slack.com/api/auth.test*' => Http::response(['ok' => true, 'team_id' => 'T_ACME', 'user_id' => 'U_YAK'])]);

    expect((new SenderPolicy)->botUserId())->toBe('U_YAK')
        ->and(Cache::get('slack-bot-user-id'))->toBe('U_YAK');
});
