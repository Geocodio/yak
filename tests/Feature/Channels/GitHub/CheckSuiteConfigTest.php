<?php

use App\Jobs\ProcessCIResultJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use Illuminate\Support\Facades\Queue;

it('skips a check_suite for a repository whose .yak/config.yml says drone', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    $secret = 'github-webhook-secret';
    config()->set('yak.channels.github', array_merge(
        (array) config('yak.channels.github'),
        ['app_id' => '123', 'private_key' => 'key', 'webhook_secret' => $secret],
    ));
    (new ChannelServiceProvider(app()))->boot();

    $repository = Repository::factory()->create(['ci_system' => 'github_actions']);
    YakTask::factory()->awaitingCi()->create(['repo' => $repository->slug, 'branch_name' => 'yak/fix-thing']);
    fakeYakFiles(['config.yml' => "version: 1\nci: drone\n"]);

    $payload = [
        'action' => 'completed',
        'check_suite' => ['head_branch' => 'yak/fix-thing', 'head_sha' => 'abc123', 'conclusion' => 'success'],
        'repository' => ['full_name' => $repository->slug],
    ];

    $this->postJson('/webhooks/ci/github', $payload, [
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), $secret),
        'X-GitHub-Event' => 'check_suite',
    ])->assertOk()->assertWebhookJson(['skipped' => 'wrong CI system']);

    Queue::assertNotPushed(ProcessCIResultJob::class);
});

it('ignores a check_suite without a commit for a thread that has a pushed commit', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    $secret = 'github-webhook-secret';
    config()->set('yak.channels.github', array_merge((array) config('yak.channels.github'), ['app_id' => '123', 'private_key' => 'key', 'webhook_secret' => $secret]));
    (new ChannelServiceProvider(app()))->boot();
    $repository = Repository::factory()->create(['ci_system' => 'github_actions']);
    $thread = Thread::factory()->create(['repo' => $repository->slug, 'branch' => 'yak/fix-thing']);
    ThreadRepository::factory()->for($thread)->create(['repo' => $repository->slug, 'branch' => 'yak/fix-thing', 'last_pushed_sha' => 'aaa', 'ci_status' => 'running']);
    $payload = [
        'action' => 'completed',
        'check_suite' => ['head_branch' => 'yak/fix-thing', 'conclusion' => 'success', 'head_repository' => ['full_name' => $repository->github_full_name]],
        'repository' => ['full_name' => $repository->github_full_name],
    ];

    $this->postJson('/webhooks/ci/github', $payload, [
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), $secret),
        'X-GitHub-Event' => 'check_suite',
    ])->assertOk()->assertWebhookJson(['skipped' => 'the branch has another commit now']);

    Queue::assertNotPushed(ProcessCIResultJob::class);
});
