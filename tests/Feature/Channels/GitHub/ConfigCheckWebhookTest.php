<?php

use App\Jobs\RunConfigCheckJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Jobs\WithdrawApprovalsOnPushJob;
use App\Models\Repository;
use App\Providers\ChannelServiceProvider;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config()->set('yak.channels.github', [
        'app_id' => '123',
        'private_key' => 'key',
        'webhook_secret' => 'secret',
        'app_bot_login' => 'yak-bot[bot]',
    ]);
    (new ChannelServiceProvider(app()))->boot();
    Queue::fake()->except([ProcessWebhookJob::class, WithdrawApprovalsOnPushJob::class]);
});

function postConfigCheckPullRequest(string $action, string $fullName = 'example-org/example-repo', string $headRepository = 'example-org/example-repo'): void
{
    $payload = [
        'action' => $action,
        'number' => 42,
        'pull_request' => [
            'html_url' => 'https://github.com/example-org/example-repo/pull/42',
            'number' => 42, 'title' => '', 'body' => '', 'draft' => false,
            'user' => ['login' => 'dev'],
            'head' => ['ref' => 'feat/x', 'sha' => 'abcd1234', 'repo' => ['full_name' => $headRepository]],
            'base' => ['ref' => 'main', 'sha' => 'base'],
            'state' => 'open',
        ],
        'repository' => ['full_name' => $fullName],
    ];

    test()->postJson('/webhooks/ci/github', $payload, [
        'X-GitHub-Event' => 'pull_request',
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'secret'),
    ])->assertOk();
}

it('dispatches the config check for pull request events that move the head', function (string $action) {
    $repository = Repository::factory()->create(['slug' => 'example-org/example-repo', 'is_active' => true, 'deployments_enabled' => false]);

    postConfigCheckPullRequest($action);

    Queue::assertPushed(RunConfigCheckJob::class, fn (RunConfigCheckJob $job): bool => $job->repositoryId === $repository->id
        && $job->pullRequestNumber === 42
        && $job->headSha === 'abcd1234');
})->with(['opened', 'reopened', 'ready_for_review', 'synchronize']);

it('keeps the synchronize response unchanged', function () {
    Repository::factory()->create(['slug' => 'example-org/example-repo', 'is_active' => true, 'deployments_enabled' => false]);

    $payload = ['action' => 'synchronize', 'pull_request' => ['number' => 42, 'html_url' => 'https://github.com/example-org/example-repo/pull/42', 'head' => ['ref' => 'feat/x', 'sha' => 'abcd1234', 'repo' => ['full_name' => 'example-org/example-repo']]], 'repository' => ['full_name' => 'example-org/example-repo']];
    $this->postJson('/webhooks/ci/github', $payload, [
        'X-GitHub-Event' => 'pull_request',
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'secret'),
    ])->assertOk()->assertWebhookJson(['skipped' => 'synchronize does not trigger review']);
});

it('dispatches nothing for an unknown repository or an unrelated action', function () {
    Repository::factory()->create(['slug' => 'example-org/example-repo', 'is_active' => true, 'deployments_enabled' => false]);

    postConfigCheckPullRequest('opened', 'someone/else');
    postConfigCheckPullRequest('labeled');

    Queue::assertNotPushed(RunConfigCheckJob::class);
});

it('dispatches nothing for an inactive repository', function () {
    Repository::factory()->create(['slug' => 'example-org/example-repo', 'is_active' => false, 'deployments_enabled' => false]);

    postConfigCheckPullRequest('opened');

    Queue::assertNotPushed(RunConfigCheckJob::class);
});

it('makes no GitHub calls while dispatching', function () {
    Http::fake();
    Repository::factory()->create(['slug' => 'example-org/example-repo', 'is_active' => true, 'deployments_enabled' => false]);

    postConfigCheckPullRequest('opened');

    Queue::assertPushed(RunConfigCheckJob::class);
    Http::assertNothingSent();
});

it('dispatches no config check for a pull request from a fork', function (string $action) {
    Repository::factory()->create(['slug' => 'example-org/example-repo', 'is_active' => true, 'deployments_enabled' => false]);

    postConfigCheckPullRequest($action, headRepository: 'someone/example-repo');

    Queue::assertNotPushed(RunConfigCheckJob::class);
})->with(['opened', 'synchronize']);

function postConfigCheckSuite(string $action, string $appId, array $pullRequests): void
{
    $payload = [
        'action' => $action,
        'check_suite' => ['app' => ['id' => $appId], 'head_sha' => 'abcd1234', 'head_branch' => 'feat/x', 'pull_requests' => $pullRequests],
        'repository' => ['full_name' => 'example-org/example-repo'],
    ];

    test()->postJson('/webhooks/ci/github', $payload, [
        'X-GitHub-Event' => 'check_suite',
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'secret'),
    ])->assertOk();
}

it('runs the config check again when Yak\'s check suite is re-requested', function () {
    $repository = Repository::factory()->create(['slug' => 'example-org/example-repo', 'is_active' => true, 'deployments_enabled' => false]);

    postConfigCheckSuite('rerequested', '123', [['number' => 42], ['number' => 43]]);

    Queue::assertPushed(RunConfigCheckJob::class, 2);
    Queue::assertPushed(RunConfigCheckJob::class, fn (RunConfigCheckJob $job): bool => $job->repositoryId === $repository->id
        && $job->pullRequestNumber === 42
        && $job->headSha === 'abcd1234');
});

it('leaves a re-requested check suite of another app alone', function () {
    Repository::factory()->create(['slug' => 'example-org/example-repo', 'is_active' => true, 'deployments_enabled' => false]);

    postConfigCheckSuite('rerequested', '999', [['number' => 42]]);

    Queue::assertNotPushed(RunConfigCheckJob::class);
});

function postConfigCheckRun(string $name): void
{
    $payload = [
        'action' => 'rerequested',
        'check_run' => ['name' => $name, 'app' => ['id' => '123'], 'head_sha' => 'abcd1234', 'pull_requests' => [['number' => 42]]],
        'repository' => ['full_name' => 'example-org/example-repo'],
    ];

    test()->postJson('/webhooks/ci/github', $payload, [
        'X-GitHub-Event' => 'check_run',
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'secret'),
    ])->assertOk();
}

it('runs the config check again when its own Re-run button is pressed', function () {
    $repository = Repository::factory()->create(['slug' => 'example-org/example-repo', 'is_active' => true, 'deployments_enabled' => false]);

    postConfigCheckRun('yak / config');

    Queue::assertPushed(RunConfigCheckJob::class, fn (RunConfigCheckJob $job): bool => $job->repositoryId === $repository->id
        && $job->pullRequestNumber === 42
        && $job->headSha === 'abcd1234');
});

it('leaves a re-run of another check alone', function () {
    Repository::factory()->create(['slug' => 'example-org/example-repo', 'is_active' => true, 'deployments_enabled' => false]);

    postConfigCheckRun('Yak review');

    Queue::assertNotPushed(RunConfigCheckJob::class);
});
