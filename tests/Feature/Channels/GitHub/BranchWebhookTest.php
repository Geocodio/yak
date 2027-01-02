<?php

use App\Enums\DeploymentStatus;
use App\Jobs\Deployments\DeployBranchJob;
use App\Jobs\Deployments\DestroyDeploymentJob;
use App\Jobs\Deployments\UpdateDeploymentJob;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\RunConfigCheckJob;
use App\Jobs\SyncPullRequestDescriptionJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Jobs\WithdrawApprovalsOnPushJob;
use App\Models\BranchDeployment;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use App\Services\RepositoryConfig;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    config()->set('yak.channels.github', ['app_id' => '123', 'private_key' => 'key', 'webhook_secret' => 'secret', 'app_bot_login' => 'yak-bot[bot]']);
    (new ChannelServiceProvider(app()))->boot();
    Queue::fake()->except([ProcessWebhookJob::class, WithdrawApprovalsOnPushJob::class]);
});

/** @param array<string, mixed> $attributes */
function branchRepository(array $attributes = []): Repository
{
    return Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web', 'is_active' => true, 'deployments_enabled' => false, ...$attributes]);
}

/** @param array<string, mixed> $payload */
function deliverBranchEvent(string $event, array $payload): TestResponse
{
    $payload = ['repository' => ['full_name' => 'acme/web'], ...$payload];

    return test()->postJson('/webhooks/ci/github', $payload, [
        'X-GitHub-Event' => $event,
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', (string) json_encode($payload), 'secret'),
    ])->assertOk();
}

function deliverHeadChange(string $action, string $headRepository = 'acme/web', string $repository = 'acme/web'): TestResponse
{
    return deliverBranchEvent('pull_request', [
        'action' => $action,
        'repository' => ['full_name' => $repository],
        'pull_request' => [
            'html_url' => 'https://github.com/acme/web/pull/42',
            'number' => 42, 'title' => '', 'body' => '', 'draft' => false, 'state' => 'open', 'merged' => false,
            'user' => ['login' => 'dev'],
            'head' => ['ref' => 'feat/x', 'sha' => 'abcd1234', 'repo' => ['full_name' => $headRepository]],
            'base' => ['ref' => 'main', 'sha' => 'base'],
        ],
    ]);
}

it('checks the config of a pull request whose head moved, without calling GitHub in the request', function (string $action): void {
    $repository = branchRepository();

    deliverHeadChange($action);

    Queue::assertPushed(RunConfigCheckJob::class, fn (RunConfigCheckJob $job): bool => $job->repositoryId === $repository->id
        && $job->pullRequestNumber === 42
        && $job->headSha === 'abcd1234');
    Http::assertNothingSent();
})->with(['opened', 'reopened', 'ready_for_review', 'synchronize']);

it('checks no config', function (string $action, array $repository, string $headRepository, string $fullName): void {
    branchRepository($repository);

    deliverHeadChange($action, $headRepository, $fullName);

    Queue::assertNotPushed(RunConfigCheckJob::class);
})->with([
    'unknown repository' => ['opened', [], 'someone/else', 'someone/else'],
    'unrelated action' => ['labeled', [], 'acme/web', 'acme/web'],
    'inactive repository' => ['opened', ['is_active' => false], 'acme/web', 'acme/web'],
    'fork opened' => ['opened', [], 'someone/web', 'acme/web'],
    'fork pushed' => ['synchronize', [], 'someone/web', 'acme/web'],
]);

it('syncs the description on a push to a pull request of Yak only', function (): void {
    branchRepository();

    deliverHeadChange('synchronize')->assertWebhookJson(['skipped' => 'synchronize does not trigger review']);
    Queue::assertNotPushed(SyncPullRequestDescriptionJob::class);

    YakTask::factory()->create(['repo' => 'acme/web', 'pr_number' => 42]);
    deliverHeadChange('synchronize');

    Queue::assertPushed(SyncPullRequestDescriptionJob::class, fn (SyncPullRequestDescriptionJob $job): bool => $job->repoSlug === 'acme/web' && $job->prNumber === 42);
});

it('runs the config check again when the check suite of Yak is re-requested', function (): void {
    $repository = branchRepository();

    deliverBranchEvent('check_suite', ['action' => 'rerequested', 'check_suite' => ['app' => ['id' => '123'], 'head_sha' => 'abcd1234', 'pull_requests' => [['number' => 42], ['number' => 43]]]]);

    Queue::assertPushed(RunConfigCheckJob::class, 2);
    Queue::assertPushed(RunConfigCheckJob::class, fn (RunConfigCheckJob $job): bool => $job->repositoryId === $repository->id
        && $job->pullRequestNumber === 43
        && $job->headSha === 'abcd1234');
});

it('runs the config check again for its own Re-run button only', function (string $event, string $appId, string $name, bool $isActive, int $checks): void {
    branchRepository(['is_active' => $isActive]);

    deliverBranchEvent($event, ['action' => 'rerequested', $event => ['name' => $name, 'app' => ['id' => $appId], 'head_sha' => 'abcd1234', 'pull_requests' => [['number' => 42]]]]);

    Queue::assertPushed(RunConfigCheckJob::class, $checks);
})->with([
    'config check' => ['check_run', '123', 'yak / config', true, 1],
    'check run Yak review' => ['check_run', '123', 'Yak review', true, 0],
    'check run Yak check' => ['check_run', '123', 'Yak check', true, 0],
    'config check of another app' => ['check_run', '999', 'yak / config', true, 0],
    'suite of another app' => ['check_suite', '999', '', true, 0],
    'inactive repository' => ['check_run', '123', 'yak / config', false, 0],
]);

it('takes no CI result from GitHub when .yak/config.yml says drone', function (): void {
    branchRepository(['ci_system' => 'github_actions']);
    YakTask::factory()->awaitingCi()->create(['repo' => 'acme/web', 'branch_name' => 'yak/fix-thing']);
    fakeYakFiles(['config.yml' => "version: 1\nci: drone\n"]);

    deliverBranchEvent('check_suite', ['action' => 'completed', 'check_suite' => ['head_branch' => 'yak/fix-thing', 'head_sha' => 'abc123', 'conclusion' => 'success']])
        ->assertWebhookJson(['skipped' => 'wrong CI system']);

    Queue::assertNotPushed(ProcessCIResultJob::class);
});

it('ignores a check suite without a commit for a thread that has a pushed commit', function (): void {
    branchRepository(['ci_system' => 'github_actions']);
    $thread = Thread::factory()->create(['repo' => 'acme/web', 'branch' => 'yak/fix-thing']);
    ThreadRepository::factory()->for($thread)->create(['repo' => 'acme/web', 'branch' => 'yak/fix-thing', 'last_pushed_sha' => 'aaa', 'ci_status' => 'running']);

    deliverBranchEvent('check_suite', ['action' => 'completed', 'check_suite' => ['head_branch' => 'yak/fix-thing', 'conclusion' => 'success', 'head_repository' => ['full_name' => 'acme/web']]])
        ->assertWebhookJson(['skipped' => 'the branch has another commit now']);

    Queue::assertNotPushed(ProcessCIResultJob::class);
});

it('deploys a preview for an opened pull request', function (): void {
    $repository = branchRepository(['deployments_enabled' => true, 'current_template_version' => 1]);

    deliverHeadChange('opened');

    Queue::assertPushed(DeployBranchJob::class);
    $this->assertDatabaseHas('branch_deployments', ['repository_id' => $repository->id, 'branch_name' => 'feat/x', 'pr_number' => 42]);
});

it('forgets a push that was stored before the pull request was opened again', function (): void {
    $deployment = BranchDeployment::factory()->for(branchRepository(['deployments_enabled' => true, 'current_template_version' => 1]))->destroyed()
        ->create(['branch_name' => 'feat/x', 'current_commit_sha' => 'old-sha', 'pushed_commit_sha' => 'stored-sha']);

    deliverHeadChange('reopened');

    expect($deployment->fresh())->current_commit_sha->toBe('abcd1234')->pushed_commit_sha->toBeNull();
});

it('deploys no preview', function (array $repository): void {
    branchRepository($repository);

    deliverHeadChange('opened');

    Queue::assertNotPushed(DeployBranchJob::class);
    $this->assertDatabaseCount('branch_deployments', 0);
})->with([
    'deployments off' => [['deployments_enabled' => false, 'current_template_version' => 1]],
    'no versioned template' => [['deployments_enabled' => true, 'current_template_version' => 0]],
]);

it('follows the branch of a live preview', function (string $event, array $payload, string $job, ?string $sha): void {
    $deployment = BranchDeployment::factory()->for(branchRepository(['deployments_enabled' => true]))->running()->create(['branch_name' => 'feat/x']);

    deliverBranchEvent($event, $payload);

    Queue::assertPushed($job, fn (object $pushed): bool => $pushed->deploymentId === $deployment->id && ($sha === null || $pushed->commitSha === $sha));
})->with([
    'push' => ['push', ['ref' => 'refs/heads/feat/x', 'after' => 'newsha5678'], UpdateDeploymentJob::class, 'newsha5678'],
    'new commits' => ['pull_request', ['action' => 'synchronize', 'pull_request' => ['number' => 1, 'html_url' => 'https://github.com/acme/web/pull/1', 'head' => ['ref' => 'feat/x', 'sha' => 'abc', 'repo' => ['full_name' => 'acme/web']]]], UpdateDeploymentJob::class, 'abc'],
    'closed' => ['pull_request', ['action' => 'closed', 'pull_request' => ['number' => 1, 'head' => ['ref' => 'feat/x', 'repo' => ['full_name' => 'acme/web']]]], DestroyDeploymentJob::class, null],
    'branch deleted' => ['delete', ['ref_type' => 'branch', 'ref' => 'feat/x'], DestroyDeploymentJob::class, null],
]);

it('keeps a preview when a tag is deleted', function (): void {
    BranchDeployment::factory()->for(branchRepository(['deployments_enabled' => true]))->running()->create(['branch_name' => 'v1']);

    deliverBranchEvent('delete', ['ref_type' => 'tag', 'ref' => 'v1']);

    Queue::assertNotPushed(DestroyDeploymentJob::class);
});

it('leaves a preview that is being torn down alone, but records a close', function (): void {
    $deployment = BranchDeployment::factory()->for(branchRepository(['deployments_enabled' => true]))->create(['branch_name' => 'feat/x', 'status' => DeploymentStatus::Destroying, 'pr_state' => 'open']);

    deliverBranchEvent('push', ['ref' => 'refs/heads/feat/x', 'after' => 'newsha']);
    deliverBranchEvent('delete', ['ref_type' => 'branch', 'ref' => 'feat/x']);
    deliverHeadChange('closed');

    expect($deployment->fresh()?->pr_state)->toBe('closed');
    Queue::assertNotPushed(DestroyDeploymentJob::class);
    Queue::assertNotPushed(UpdateDeploymentJob::class);
});

it('leaves the preview of a branch alone for a fork with the same branch name', function (string $action): void {
    $deployment = BranchDeployment::factory()->for(branchRepository(['deployments_enabled' => true, 'current_template_version' => 1]))->running()->create(['branch_name' => 'feat/x', 'pr_state' => 'open']);

    deliverHeadChange($action, 'someone/web');

    Queue::assertNotPushed(DeployBranchJob::class);
    Queue::assertNotPushed(UpdateDeploymentJob::class);
    Queue::assertNotPushed(DestroyDeploymentJob::class);
    expect($deployment->fresh()?->pr_state)->toBe('open')->and(BranchDeployment::count())->toBe(1);
})->with(['opened', 'reopened', 'synchronize', 'closed']);

it('reads the config again after a push to the default branch only', function (string $branch, bool $isKept): void {
    $repository = branchRepository();
    Cache::put(RepositoryConfig::headCacheKey($repository), str_repeat('1', 40));

    deliverBranchEvent('push', ['ref' => "refs/heads/{$branch}", 'after' => str_repeat('2', 40)]);

    expect(Cache::has(RepositoryConfig::headCacheKey($repository)))->toBe($isKept);
})->with([['main', false], ['yak/task-1', true]]);
