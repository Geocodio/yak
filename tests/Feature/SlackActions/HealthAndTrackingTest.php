<?php

use App\Channels\Slack\HealthCheck;
use App\Channels\Slack\InteractivityHealthCheck;
use App\Channels\Slack\InteractivityTracker;
use App\Channels\Slack\NotificationDriver;
use App\Enums\NotificationType;
use App\Enums\TaskStatus;
use App\Models\YakTask;
use App\Services\HealthCheck\HealthSection;
use App\Services\HealthCheck\HealthStatus;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config(['yak.channels.slack.bot_token' => 'xoxb-test']);
});

it('names both Slack checks in the channel section', function (): void {
    expect([(new HealthCheck)->id(), (new HealthCheck)->name(), (new HealthCheck)->section()])->toBe(['slack', 'Slack', HealthSection::Channels])
        ->and([(new InteractivityHealthCheck)->id(), (new InteractivityHealthCheck)->name(), (new InteractivityHealthCheck)->section()])->toBe(['slack-interactivity', 'Slack Interactivity', HealthSection::Channels]);
});

it('reports what auth.test answers', function (Closure $answer, HealthStatus $status, array $details): void {
    Http::fake(['slack.com/api/auth.test' => $answer]);

    $result = (new HealthCheck)->run();

    expect($result->status)->toBe($status)->and($result->detail)->toContain(...$details);
})->with([
    'connected' => [fn () => Http::response(['ok' => true, 'team' => 'Yak', 'user' => 'yak-bot']), HealthStatus::Ok, ['Yak', 'yak-bot']],
    'a refused token' => [fn () => Http::response(['ok' => false, 'error' => 'invalid_auth']), HealthStatus::Error, ['invalid_auth']],
    'status 401' => [fn () => Http::response('Unauthorized', 401), HealthStatus::Error, ['401']],
    'no connection' => [fn () => throw new ConnectionException('getaddrinfo failed'), HealthStatus::Error, ['Unreachable']],
]);

it('suspects a missing request URL only after ten messages with buttons and no click', function (): void {
    $run = fn () => (new InteractivityHealthCheck)->run();

    expect($run())->status->toBe(HealthStatus::Ok)->detail->toContain('untested');

    foreach (range(1, 9) as $ignored) {
        InteractivityTracker::recordSent();
    }

    expect($run())->status->toBe(HealthStatus::Ok)->detail->toContain('thread replies');

    InteractivityTracker::recordSent();
    $result = $run();

    expect($result)->status->toBe(HealthStatus::Error)->detail->toContain('10 button-bearing clarification', 'Interactivity', '/webhooks/slack/interactive')
        ->and($result->action?->url)->toBe('https://api.slack.com/apps');

    InteractivityTracker::recordReceived();

    expect($run())->status->toBe(HealthStatus::Ok)->detail->toContain('1 of 10');
});

it('counts a sent message only when it is a question with buttons', function (NotificationType $type, ?array $options, int $counted): void {
    Http::fake(['slack.com/api/*' => Http::response(['ok' => true])]);
    $task = YakTask::factory()->create([
        'status' => TaskStatus::AwaitingClarification, 'source' => 'slack', 'slack_channel' => 'C1', 'slack_thread_ts' => '1.2',
        'repo' => 'unknown', 'session_id' => null, 'clarification_options' => $options,
    ]);

    (new NotificationDriver)->send($task, $type, 'Which repo?');

    expect(InteractivityTracker::sentCount())->toBe($counted);
})->with([
    'a question with buttons' => [NotificationType::Clarification, ['acme/web', 'acme/api'], 1],
    'a question without options' => [NotificationType::Clarification, null, 0],
    'a result' => [NotificationType::Result, ['acme/web'], 0],
]);
