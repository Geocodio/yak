<?php

use App\Channels\Slack\NotificationDriver;
use App\Enums\NotificationType;
use App\Models\BranchDeployment;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/helpers.php';

beforeEach(function () {
    config()->set('yak.channels.slack.bot_token', 'xoxb-test');
});

it('posts into the thread of the task, and nothing without a bot token', function () {
    slackIntakeHttp();
    $task = YakTask::factory()->create(['source' => 'slack', 'slack_channel' => 'C_NOTIFY', 'slack_thread_ts' => '222.333']);

    (new NotificationDriver)->send($task, NotificationType::Result, 'PR created: https://github.com/org/repo/pull/42');

    assertSlackThreadReply('C_NOTIFY', '222.333', 'PR created');

    config()->set('yak.channels.slack.bot_token', '');
    (new NotificationDriver)->send($task, NotificationType::Progress, 'should not be sent');

    Http::assertSentCount(1);
});

it('sends a direct message to the Slack account of the email address, which it looks up once', function () {
    slackIntakeHttp(['slack.com/api/users.lookupByEmail*' => Http::response(['ok' => true, 'user' => ['id' => 'U_JANE']])]);
    $user = User::factory()->create(['email' => 'jane@example.com']);
    $task = YakTask::factory()->create(['source' => 'dashboard', 'repo' => 'acme/api', 'pr_url' => 'https://github.com/acme/api/pull/412']);
    $send = fn () => (new NotificationDriver)->sendDirect($user, $task, NotificationType::Result, 'All green.', 'PR ready: Fix null postal code');

    $send();
    $send();

    expect($user->fresh()->slack_user_id)->toBe('U_JANE')
        ->and(slackIntakeSent('users.lookupByEmail'))->toHaveCount(1)
        ->and(slackIntakeSent('users.lookupByEmail')[0]['email'])->toBe('jane@example.com');
    $posts = slackIntakeSent('chat.postMessage');
    expect($posts)->toHaveCount(2)
        ->and($posts[0]['channel'])->toBe('U_JANE')
        ->and($posts[0]['text'])->toBe('PR ready: Fix null postal code')
        ->and($posts[0]->data())->not->toHaveKey('thread_ts')
        ->and(json_encode($posts[0]['blocks'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
        ->toContain('*PR ready: Fix null postal code*')
        ->toContain("acme/api · Task #{$task->id} · from Dashboard")
        ->toContain('"View PR"')
        ->toContain('"Open thread"');
});

it('sends nothing to an email address without a Slack account and looks again next time', function () {
    slackIntakeHttp(['slack.com/api/users.lookupByEmail*' => Http::response(['ok' => false, 'error' => 'users_not_found'])]);
    $user = User::factory()->create();
    $task = YakTask::factory()->create(['source' => 'dashboard']);
    $send = fn () => (new NotificationDriver)->sendDirect($user, $task, NotificationType::Error, 'Broke.', 'Failed: x');

    $send();
    $send();

    expect($user->fresh()->slack_user_id)->toBeNull()
        ->and(slackIntakeSent('users.lookupByEmail'))->toHaveCount(2)
        ->and(slackIntakeSent('chat.postMessage'))->toBe([]);
});

it('adds buttons for a ready preview and for answering in Linear', function () {
    slackIntakeHttp();
    $user = User::factory()->create(['slack_user_id' => 'U_KNOWN']);
    $repository = Repository::factory()->create(['slug' => 'acme/api']);
    BranchDeployment::factory()->create(['repository_id' => $repository->id, 'branch_name' => 'yak/eng-231', 'status' => 'running', 'hostname' => 'eng-231.yak.example.test']);
    $task = YakTask::factory()->create(['source' => 'linear', 'repo' => 'acme/api', 'branch_name' => 'yak/eng-231', 'external_id' => 'LINEAR-ENG-231', 'external_url' => 'https://linear.app/acme/issue/ENG-231']);

    (new NotificationDriver)->sendDirect($user, $task, NotificationType::Reminder, 'Still need a pick.', 'Still waiting for your answer: x');

    [$post] = slackIntakeSent('chat.postMessage');
    expect(json_encode($post['blocks'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
        ->toContain('"Open preview"')
        ->toContain('https://eng-231.yak.example.test')
        ->toContain('"Answer in Linear"')
        ->toContain('https://linear.app/acme/issue/ENG-231')
        ->toContain('from Linear ENG-231')
        ->and($post['blocks'][3]['elements'][0]['action_id'])->toBe('yak_view_task')
        ->and($post['blocks'][3]['elements'][0]['style'])->toBe('primary');
});
