<?php

use App\Jobs\SyncPullRequestDescriptionJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Jobs\WithdrawApprovalsOnPushJob;
use App\Models\Repository;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config()->set('yak.channels.github', ['app_id' => '123', 'private_key' => 'key', 'webhook_secret' => 'secret', 'app_bot_login' => 'yak-bot[bot]']);
    (new ChannelServiceProvider(app()))->boot();
    Queue::fake()->except([ProcessWebhookJob::class, WithdrawApprovalsOnPushJob::class]);
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web', 'is_active' => true, 'deployments_enabled' => false]);
});

function postSynchronize(): void
{
    $payload = [
        'action' => 'synchronize',
        'pull_request' => ['number' => 9, 'html_url' => 'https://github.com/acme/web/pull/9', 'head' => ['ref' => 'yak/x', 'sha' => 'abcd1234']],
        'repository' => ['full_name' => 'acme/web'],
    ];

    test()->postJson('/webhooks/ci/github', $payload, [
        'X-GitHub-Event' => 'pull_request',
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'secret'),
    ])->assertOk();
}

it('syncs the description of a Yak pull request on every push', function () {
    YakTask::factory()->create(['repo' => 'acme/web', 'pr_number' => 9]);

    postSynchronize();

    Queue::assertPushed(SyncPullRequestDescriptionJob::class, fn (SyncPullRequestDescriptionJob $job): bool => $job->repoSlug === 'acme/web' && $job->prNumber === 9);
});

it('syncs nothing for a pull request a person opened', function () {
    postSynchronize();

    Queue::assertNotPushed(SyncPullRequestDescriptionJob::class);
});
