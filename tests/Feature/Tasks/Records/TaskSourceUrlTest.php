<?php

use App\Models\YakTask;
use App\Support\TaskSourceUrl;

it('links a task back to where it came from', function (array $attributes, ?string $workspace, ?string $url) {
    config()->set('yak.channels.slack.workspace_url', $workspace);

    expect(TaskSourceUrl::resolve(YakTask::factory()->make(['external_url' => null, ...$attributes])))->toBe($url);
})->with(function () {
    $slack = ['source' => 'slack', 'slack_channel' => 'C1234567', 'slack_thread_ts' => '1700000000.123456'];
    $event = json_encode(['context' => 'Sentry event: https://sentry.io/organizations/acme/issues/12345/events/abc123/']);

    return [
        'Slack' => [$slack, 'https://acme.slack.com/', 'https://acme.slack.com/archives/C1234567/p1700000000123456'],
        'Slack without a workspace' => [$slack, null, null],
        'Slack without a channel' => [[...$slack, 'slack_channel' => null], 'https://acme.slack.com', null],
        'Slack without a thread' => [[...$slack, 'slack_thread_ts' => null], 'https://acme.slack.com', null],
        'Linear' => [['source' => 'linear', 'external_url' => 'https://linear.app/acme/issue/ACM-42/fix-the-bug'], null, 'https://linear.app/acme/issue/ACM-42/fix-the-bug'],
        'Linear without a URL' => [['source' => 'linear'], null, null],
        'Sentry' => [['source' => 'sentry', 'external_url' => 'https://sentry.io/organizations/acme/issues/99/', 'context' => $event], null, 'https://sentry.io/organizations/acme/issues/99/'],
        'older Sentry task with the event URL' => [['source' => 'sentry', 'context' => $event], null, 'https://sentry.io/organizations/acme/issues/12345/'],
        'flaky test' => [['source' => 'flaky-test', 'external_url' => 'https://github.com/acme/app/actions/runs/1'], null, 'https://github.com/acme/app/actions/runs/1'],
        'CI failure' => [['source' => 'ci-failure', 'external_url' => 'https://github.com/acme/app/actions/runs/2'], null, 'https://github.com/acme/app/actions/runs/2'],
        'a source without a link' => [['source' => 'system', 'external_url' => 'https://example.com'], null, null],
    ];
});
