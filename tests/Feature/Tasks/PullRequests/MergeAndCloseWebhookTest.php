<?php

use App\Enums\TaskMode;
use App\Models\PrReview;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    config()->set('yak.channels.github', array_merge((array) config('yak.channels.github'), ['app_id' => '123', 'private_key' => 'key', 'webhook_secret' => 'secret']));
    (new ChannelServiceProvider(app()))->boot();
});

function tasksG1Webhook(mixed $test, array $payload, string $event = 'pull_request', ?string $signature = null): TestResponse
{
    $body = json_encode($payload);

    return $test->call('POST', '/webhooks/github', content: $body, server: [
        'HTTP_X-Hub-Signature-256' => $signature ?? 'sha256=' . hash_hmac('sha256', $body, 'secret'),
        'HTTP_X-GitHub-Event' => $event,
        'CONTENT_TYPE' => 'application/json',
    ]);
}

test('a closed pull request is stamped on its task and reviews as merged or as closed', function (bool $merged) {
    $url = 'https://github.com/acme/api/pull/100';
    $task = YakTask::factory()->success()->create(['mode' => TaskMode::Review, 'pr_url' => $url]);
    $review = PrReview::factory()->create(['yak_task_id' => $task->id, 'pr_url' => $url, 'pr_number' => 100, 'repo' => 'acme/api']);

    tasksG1Webhook($this, ['action' => 'closed', 'pull_request' => ['html_url' => $url, 'merged' => $merged, 'merged_at' => $merged ? '2026-04-11T07:00:00Z' : null, 'closed_at' => '2026-04-11T08:00:00Z']])
        ->assertOk()->assertWebhookJson(['ok' => true, 'updated' => true]);

    expect($task->refresh()->pr_merged_at?->toIso8601ZuluString())->toBe($merged ? '2026-04-11T07:00:00Z' : null)
        ->and($task->pr_closed_at?->toIso8601ZuluString())->toBe($merged ? null : '2026-04-11T08:00:00Z')
        ->and($review->refresh()->pr_closed_at?->toIso8601ZuluString())->toBe('2026-04-11T08:00:00Z')
        ->and($review->pr_merged_at?->toIso8601ZuluString())->toBe($merged ? '2026-04-11T07:00:00Z' : null);
})->with(['merged' => true, 'closed' => false]);

test('the webhook refuses a wrong signature and skips what it does not know', function () {
    $closed = ['action' => 'closed', 'pull_request' => ['html_url' => 'https://github.com/org/repo/pull/999', 'merged' => true]];

    tasksG1Webhook($this, $closed, signature: 'sha256=invalid')->assertForbidden();
    tasksG1Webhook($this, ['action' => 'created'], 'label')->assertOk()->assertWebhookJson(['skipped' => 'unhandled event: label']);
    tasksG1Webhook($this, $closed)->assertOk()->assertWebhookJson(['skipped' => 'no task found for PR']);
});
