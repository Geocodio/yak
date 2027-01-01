<?php

use App\Actions\BackfillOpenPrDeployments;
use App\Channels\GitHub\AppService as GitHubAppService;
use App\Enums\DeploymentStatus;
use App\Jobs\Deployments\DeployBranchJob;
use App\Models\BranchDeployment;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\YakTask;
use Illuminate\Support\Facades\Bus;

beforeEach(function () {
    Bus::fake();
    config()->set('yak.channels.github.installation_id', 12345);
    $this->repository = Repository::factory()->create(['github_full_name' => 'acme/widgets', 'deployments_enabled' => true, 'setup_status' => 'ready', 'current_template_version' => 1]);
});

/** @param  list<array<string, mixed>>  $pulls */
function tasksG1OpenPulls(array $pulls): void
{
    test()->mock(GitHubAppService::class)->shouldReceive('listOpenPullRequests')->with(12345, 'acme/widgets')->andReturn($pulls);
}

function tasksG1Head(string $ref, int $number, string $repo = 'acme/widgets', array $more = []): array
{
    return $more + ['number' => $number, 'head' => ['ref' => $ref, 'sha' => "sha-{$number}", 'repo' => ['full_name' => $repo]]];
}

it('deploys each open pull request without a preview, drafts and Yak ones too, and no fork', function () {
    $existing = BranchDeployment::factory()->running()->create(['repository_id' => $this->repository->id, 'branch_name' => 'old', 'pr_number' => 7, 'current_commit_sha' => 'oldsha']);
    $task = YakTask::factory()->create(['thread_id' => Thread::factory()->create()->id, 'repo' => $this->repository->slug, 'branch_name' => 'new']);
    tasksG1OpenPulls([
        tasksG1Head('old', 7),
        tasksG1Head('new', 8),
        tasksG1Head('bot', 9, more: ['draft' => true, 'user' => ['login' => 'yak-bot[bot]']]),
        tasksG1Head('forked', 10, 'forker/widgets'),
    ]);

    expect(app(BackfillOpenPrDeployments::class)($this->repository))->toBe(2);

    $created = BranchDeployment::withoutGlobalScopes()->where('branch_name', 'new')->sole();
    expect($created)->status->toBe(DeploymentStatus::Pending)->pr_number->toBe(8)->pr_state->toBe('open')->current_commit_sha->toBe('sha-8')->yak_task_id->toBe($task->id)
        ->and($existing->fresh())->status->toBe(DeploymentStatus::Running)->current_commit_sha->toBe('oldsha')
        ->and(BranchDeployment::withoutGlobalScopes()->pluck('branch_name')->sort()->values()->all())->toBe(['bot', 'new', 'old']);
    Bus::assertDispatched(DeployBranchJob::class, 2);
    Bus::assertDispatched(DeployBranchJob::class, fn ($job) => $job->deploymentId === $created->id);
});

it('delays the boots past the running cap by a minute each', function () {
    config()->set('yak.deployments.running_cap', 2);
    tasksG1OpenPulls(array_map(fn (int $number) => tasksG1Head("b{$number}", $number), [1, 2, 3, 4]));

    app(BackfillOpenPrDeployments::class)($this->repository);

    expect(Bus::dispatched(DeployBranchJob::class)->map(fn ($job) => $job->delay === null ? 0 : (int) now()->diffInSeconds($job->delay))->all())->toBe([0, 0, 60, 120]);
});
