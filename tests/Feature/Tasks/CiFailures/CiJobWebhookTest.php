<?php

use App\Jobs\HandleCiJobFailureJob;
use App\Jobs\RecordCiJobGreenJob;
use App\Jobs\SyncThreadCiChecksJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\CiDefaultBranchGreen;
use App\Models\CiJobFailure;
use App\Models\Repository;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake()->except(ProcessWebhookJob::class);
    config()->set('yak.channels.github', ['app_id' => '123', 'private_key' => 'key', 'webhook_secret' => 'secret']);
    (new ChannelServiceProvider(app()))->boot();

    $this->repository = Repository::factory()->create([
        'slug' => 'widgets-slug',
        'github_full_name' => 'acme/widgets',
        'ci_system' => 'github_actions',
        'default_branch' => 'main',
    ]);
});

/** @param  array<string, mixed>  $payload */
function tasksG3Webhook(string $event, array $payload): void
{
    test()->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => $event,
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'secret'),
    ])->assertOk();
}

/**
 * @param  array<string, mixed>  $job
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function tasksG3JobEvent(array $job = [], array $overrides = []): array
{
    return array_replace_recursive([
        'action' => 'completed',
        'workflow_job' => array_merge([
            'name' => 'Test (Main)',
            'workflow_name' => 'CI',
            'conclusion' => 'failure',
            'head_branch' => 'feature/x',
            'head_sha' => 'sha-1',
            'run_id' => 77,
            'completed_at' => '2026-11-18T10:00:00Z',
        ], $job),
        'repository' => ['id' => 1, 'full_name' => 'acme/widgets'],
        'sender' => ['login' => 'octocat', 'type' => 'User'],
    ], $overrides);
}

/** @param  array<string, mixed>  $attributes */
function tasksG3WidgetsFailure(string $branch, array $attributes = []): CiJobFailure
{
    return CiJobFailure::factory()->create(['repo' => 'widgets-slug', 'branch' => $branch, ...$attributes]);
}

function tasksG3RunGreen(string $headRepository = 'acme/widgets', string $event = 'push', string $branch = 'main', bool $isTag = false, string $headSha = 'sha-1'): void
{
    configureFakeGitHubApp();
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/acme/widgets/actions/runs/77' => Http::response(['head_repository' => ['full_name' => $headRepository], 'head_sha' => $headSha, 'event' => $event]),
        'api.github.com/repos/acme/widgets/git/ref/tags/*' => Http::response([], $isTag ? 200 : 404),
    ]);

    app()->call([new RecordCiJobGreenJob(test()->repository->id, tasksG3JobEvent(['conclusion' => 'success', 'head_branch' => $branch])), 'handle']);
}

it('queues nothing for jobs that do not count', function (): void {
    config()->set('yak.ci_failure.ignored_branch_prefixes', ['yak/', 'dependabot/']);

    foreach ([
        tasksG3JobEvent(overrides: ['action' => 'in_progress']),
        tasksG3JobEvent(['conclusion' => 'cancelled']),
        tasksG3JobEvent(['conclusion' => 'skipped']),
        tasksG3JobEvent(['head_branch' => 'yak/fix-1']),
        tasksG3JobEvent(['head_branch' => 'dependabot/npm/foo']),
        tasksG3JobEvent(['head_branch' => null]),
        tasksG3JobEvent(['head_branch' => '']),
        tasksG3JobEvent(overrides: ['sender' => ['type' => 'Bot']]),
        tasksG3JobEvent(overrides: ['sender' => ['login' => 'renovate[bot]']]),
        tasksG3JobEvent(['name' => 'Deploy staging']),
        tasksG3JobEvent(['name' => 'Notify Slack (tests)']),
        tasksG3JobEvent(overrides: ['repository' => ['id' => 2, 'full_name' => 'acme/unknown']]),
        // A passing job changes nothing off the default branch without an open failure.
        tasksG3JobEvent(['conclusion' => 'success']),
    ] as $payload) {
        tasksG3Webhook('workflow_job', $payload);
    }

    foreach ([['is_active' => false], ['is_active' => true, 'ci_system' => 'drone']] as $state) {
        $this->repository->update($state);
        tasksG3Webhook('workflow_job', tasksG3JobEvent());
    }

    Queue::assertNothingPushed();
});

it('queues the failure job for failed and timed out jobs, audit jobs and default branch bots', function (array $job, array $overrides): void {
    tasksG3Webhook('workflow_job', tasksG3JobEvent($job, $overrides));

    Queue::assertPushed(HandleCiJobFailureJob::class, fn (HandleCiJobFailureJob $queued): bool => $queued->repositoryId === $this->repository->id
        && $queued->workflowJobPayload == tasksG3JobEvent($job, $overrides));
})->with([
    'failure' => [[], []],
    'timed out audit job' => [['conclusion' => 'timed_out', 'name' => 'Security Audit'], []],
    'bot on the default branch' => [['head_branch' => 'main'], ['sender' => ['login' => 'merge-queue[bot]', 'type' => 'Bot']]],
]);

it('queues the green job for the default branch and for a job with an unresolved failure, bots included', function (): void {
    tasksG3WidgetsFailure('feature/y');
    tasksG3WidgetsFailure('feature/z', ['job_name' => 'Lint']);
    tasksG3WidgetsFailure('feature/w', ['workflow_name' => 'Nightly']);
    tasksG3WidgetsFailure('feature/v', ['resolved_at' => now()]);
    tasksG3WidgetsFailure('feature/u', ['repo' => 'other']);

    foreach (['feature/z', 'feature/w', 'feature/v', 'feature/u'] as $branch) {
        tasksG3Webhook('workflow_job', tasksG3JobEvent(['conclusion' => 'success', 'head_branch' => $branch]));
    }
    Queue::assertNothingPushed();

    tasksG3Webhook('workflow_job', tasksG3JobEvent(['conclusion' => 'success', 'head_branch' => 'feature/y'], ['sender' => ['type' => 'Bot']]));
    tasksG3Webhook('workflow_job', tasksG3JobEvent(['conclusion' => 'success', 'head_branch' => 'main']));

    Queue::assertPushed(RecordCiJobGreenJob::class, 2);
    Queue::assertPushed(RecordCiJobGreenJob::class, fn (RecordCiJobGreenJob $job): bool => $job->repositoryId === $this->repository->id);
    Queue::assertNotPushed(HandleCiJobFailureJob::class);
});

it('closes the failures a green default branch job fixes and stores when it passed', function (): void {
    $older = tasksG3WidgetsFailure('main', ['failed_at' => '2026-11-18 10:00:00']);
    $newer = tasksG3WidgetsFailure('main', ['failed_at' => '2026-11-18 11:00:00']);
    $untouched = [
        tasksG3WidgetsFailure('feature/y'),
        tasksG3WidgetsFailure('main', ['job_name' => 'Lint']),
        tasksG3WidgetsFailure('main', ['workflow_name' => 'Nightly']),
        tasksG3WidgetsFailure('main', ['repo' => 'other']),
    ];
    CiDefaultBranchGreen::factory()->create(['repo' => 'widgets-slug', 'completed_at' => '2026-11-18 08:00:00']);

    tasksG3RunGreen();

    expect($older->fresh())->resolution->toBe('green')->resolved_at->not->toBeNull()
        ->and($newer->fresh()->resolved_at)->toBeNull()
        ->and(array_map(fn (CiJobFailure $failure) => $failure->fresh()->resolved_at, $untouched))->toBe([null, null, null, null])
        ->and(CiDefaultBranchGreen::count())->toBe(1)
        ->and(CiDefaultBranchGreen::latestFor('widgets-slug', 'CI', 'Test (Main)')?->toIso8601String())->toBe('2026-11-18T10:00:00+00:00')
        ->and(CiDefaultBranchGreen::latestFor('widgets-slug', 'CI', 'Lint'))->toBeNull();
});

it('never moves the default branch green backwards, and keeps none for another branch', function (): void {
    CiDefaultBranchGreen::factory()->create(['repo' => 'widgets-slug', 'completed_at' => '2026-11-18 12:00:00']);
    $failure = tasksG3WidgetsFailure('feature/y', ['failed_at' => '2026-11-18 09:00:00']);

    tasksG3RunGreen();
    tasksG3RunGreen(branch: 'feature/y');

    expect($failure->fresh()->resolution)->toBe('green')
        ->and(CiDefaultBranchGreen::sole()->completed_at->toDateTimeString())->toBe('2026-11-18 12:00:00');
});

it('ignores a green that is not from the repository at the reported commit', function (array $run): void {
    $failure = tasksG3WidgetsFailure($run['branch'] ?? 'main');

    tasksG3RunGreen(...$run);

    expect($failure->fresh()->resolved_at)->toBeNull()
        ->and(CiDefaultBranchGreen::count())->toBe(0);
})->with([
    'fork run' => [['headRepository' => 'fork/widgets']],
    'untrusted event' => [['event' => 'issue_comment']],
    'other head commit' => [['headSha' => 'other-sha']],
    'tag' => [['branch' => 'v1.2.0', 'isTag' => true]],
]);

it('closes the failures of a branch when it is deleted or its pull request closes, but not of a fork or the default branch', function (): void {
    $deleted = tasksG3WidgetsFailure('feature/x');
    $closed = tasksG3WidgetsFailure('feature/y');
    $fromFork = tasksG3WidgetsFailure('feature/z');
    $default = tasksG3WidgetsFailure('main');
    $elsewhere = tasksG3WidgetsFailure('feature/x', ['repo' => 'other']);
    $repository = ['id' => 1, 'full_name' => 'acme/widgets'];
    $close = fn (string $branch, string $head = 'acme/widgets') => tasksG3Webhook('pull_request', [
        'action' => 'closed',
        'pull_request' => ['html_url' => 'https://github.com/acme/widgets/pull/9', 'head' => ['ref' => $branch, 'repo' => ['full_name' => $head]]],
        'repository' => $repository,
    ]);

    tasksG3Webhook('delete', ['ref_type' => 'tag', 'ref' => 'feature/x', 'repository' => $repository]);
    expect($deleted->fresh()->resolved_at)->toBeNull();

    tasksG3Webhook('delete', ['ref_type' => 'branch', 'ref' => 'feature/x', 'repository' => $repository]);
    $close('feature/y');
    $close('feature/z', 'fork/widgets');
    $close('main');

    expect($deleted->fresh())->resolution->toBe('branch_deleted')->resolved_at->not->toBeNull()
        ->and($closed->fresh())->resolution->toBe('pr_closed')
        ->and($fromFork->fresh()->resolved_at)->toBeNull()
        ->and($default->fresh()->resolved_at)->toBeNull()
        ->and($elsewhere->fresh()->resolved_at)->toBeNull();

    $this->repository->update(['is_active' => false]);
    $close('feature/z');

    expect($fromFork->fresh()->resolved_at)->toBeNull();
});

it('queues a fresh read of the thread checks whenever a job on its branch moves', function (): void {
    $task = YakTask::factory()->awaitingCi()->create(['repo' => 'widgets-slug', 'branch_name' => 'yak/fix']);

    YakTask::factory()->awaitingCi()->create(['repo' => 'widgets-slug', 'branch_name' => 'yak/other']);
    YakTask::factory()->awaitingCi()->create(['repo' => 'other', 'branch_name' => 'yak/fix']);

    tasksG3Webhook('workflow_job', tasksG3JobEvent(['head_branch' => 'yak/fix', 'conclusion' => null], ['action' => 'queued']));

    Queue::assertPushed(SyncThreadCiChecksJob::class, 1);
    Queue::assertPushed(SyncThreadCiChecksJob::class, fn (SyncThreadCiChecksJob $job): bool => $job->threadId === $task->thread_id);
});
