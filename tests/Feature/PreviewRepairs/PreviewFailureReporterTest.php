<?php

use App\Channels\Slack\PreviewRepairMessenger;
use App\Enums\BuiltInAutomation;
use App\Enums\DeploymentStatus;
use App\Jobs\Deployments\ReportPreviewFailureJob;
use App\Jobs\Deployments\UpdateDeploymentJob;
use App\Jobs\RunYakJob;
use App\Models\BranchDeployment;
use App\Models\ClaudeAccount;
use App\Models\Observation;
use App\Models\PreviewRepair;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\Automations\BuiltInAutomations;
use App\Services\DeploymentContainerManager;
use App\Services\PreviewManifestResolver;
use App\Services\PreviewRepair\PreviewFailureReporter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    ClaudeAccount::factory()->system()->create(['is_default' => true]);
    Queue::fake();
    $this->messenger = Mockery::mock(PreviewRepairMessenger::class)->shouldIgnoreMissing();
    $this->app->instance(PreviewRepairMessenger::class, $this->messenger);
    $this->repository = Repository::factory()->create(['deployments_enabled' => true]);
});

function restBrokenPreview(Repository $repository, string $reason = 'deploy: Failed to start container: boom', array $attributes = []): BranchDeployment
{
    return BranchDeployment::factory()->for($repository)->failed($reason)->create(['current_commit_sha' => fake()->sha1(), ...$attributes]);
}

function restReportPreview(BranchDeployment $deployment, ?string $message = null, ?string $sha = null): ?PreviewRepair
{
    return app(PreviewFailureReporter::class)->report($deployment, $message, $sha);
}

function restFinishInvestigation(PreviewRepair $repair): void
{
    YakTask::query()->whereKey($repair->yak_task_id)->update(['status' => 'success']);
    $repair->update(['verdict' => 'branch']);
}

it('opens a repair task for the first failure', function () {
    $deployment = restBrokenPreview($this->repository);

    $repair = restReportPreview($deployment);

    $task = YakTask::sole();
    expect($repair->yak_task_id)->toBe($task->id)
        ->and($task->source)->toBe('preview-repair')
        ->and($task->external_id)->toBe("preview-repair-{$repair->id}")
        ->and($task->external_url)->toBe(route('deployments.show', $deployment))
        ->and(json_decode($task->context, true))->toMatchArray([
            'preview_repair_id' => $repair->id,
            'deployment_id' => $deployment->id,
            'branch_name' => $deployment->branch_name,
            'head_sha' => $deployment->current_commit_sha,
            'phase' => 'lifecycle',
            'error_excerpt' => 'Failed to start container: boom',
        ])
        ->and($repair->deployments->pluck('id')->all())->toBe([$deployment->id])
        ->and(Observation::where('kind', 'preview_repair.task_created')->sole()->metadata)->toMatchArray(['error' => 'Failed to start container: boom']);
    Queue::assertPushed(RunYakJob::class);
});

it('attaches a second failure with the same cause to the one task', function () {
    $reason = 'deploy: bad token ghp_' . str_repeat('a', 36);
    $first = restReportPreview(restBrokenPreview($this->repository, $reason));
    $second = restReportPreview(restBrokenPreview($this->repository, $reason));

    expect($second->id)->toBe($first->id)
        ->and(PreviewRepair::count())->toBe(1)
        ->and(YakTask::count())->toBe(1)
        ->and($first->fresh()->deployments)->toHaveCount(2)
        ->and(Observation::where('kind', 'preview_repair.duplicate')->sole())
        ->yak_task_id->toBe($first->yak_task_id)
        ->reference_url->not->toBeNull()
        ->metadata->toHaveKeys(['branch', 'phase'])
        ->metadata->toMatchArray(['error' => 'bad token [redacted]']);
});

it('starts a separate repair for a different cause', function () {
    restReportPreview(restBrokenPreview($this->repository));
    restReportPreview(restBrokenPreview($this->repository, 'deploy: Failed to clone template snapshot: gone'));

    expect(PreviewRepair::count())->toBe(2)->and(YakTask::count())->toBe(2);
});

it('never investigates the preview of a repair branch', function () {
    YakTask::factory()->create(['source' => 'preview-repair', 'repo' => $this->repository->slug, 'branch_name' => 'yak/preview-repair-1']);
    $deployment = restBrokenPreview($this->repository, attributes: ['branch_name' => 'yak/preview-repair-1']);
    $this->messenger->shouldReceive('repairPreviewFailed')->once()->with(Mockery::on(fn ($given) => $given->is($deployment)));

    expect(restReportPreview($deployment))->toBeNull()
        ->and(PreviewRepair::count())->toBe(0)
        ->and(Observation::where('kind', 'preview_repair.loop_guard')->exists())->toBeTrue();
});

it('skips a preview already investigated at the same commit', function () {
    $deployment = restBrokenPreview($this->repository);
    restFinishInvestigation(restReportPreview($deployment));

    expect(restReportPreview($deployment->fresh()))->toBeNull()
        ->and(YakTask::count())->toBe(1)
        ->and(Observation::where('kind', 'preview_repair.already_investigated')->sole()->reference_url)->toBe(route('deployments.show', $deployment));
});

it('records a failed refresh under the commit it moved to, and investigates a later one', function () {
    $deployment = BranchDeployment::factory()->for($this->repository)->running()->create(['current_commit_sha' => 'oldsha']);
    $first = restReportPreview($deployment, 'Command failed (phase=refresh): first cause', 'secondsha');

    expect(json_decode($first->task->context, true)['head_sha'])->toBe('secondsha')
        ->and($first->deployments->first()->pivot->head_sha)->toBe('secondsha');

    restFinishInvestigation($first);
    $second = restReportPreview($deployment->fresh(), 'Command failed (phase=refresh): other cause', 'thirdsha');

    expect($second)->not->toBeNull()->and($second->id)->not->toBe($first->id);
});

it('stops at three repair tasks per repository and day, and says so once', function () {
    $this->messenger->shouldReceive('capReached')->once();

    foreach (['alpha', 'bravo', 'charlie', 'delta', 'echo'] as $cause) {
        restReportPreview(restBrokenPreview($this->repository, "deploy: cause {$cause}"));
    }

    expect(YakTask::count())->toBe(3)
        ->and(PreviewRepair::count())->toBe(3)
        ->and(Observation::where('kind', 'preview_repair.capped')->exists())->toBeTrue();

    $this->travel(1)->days();

    expect(restReportPreview(restBrokenPreview($this->repository, 'deploy: cause foxtrot')))->not->toBeNull();
});

it('does nothing when the repository turned it off', function (string $column) {
    $this->repository->update([$column => false]);

    expect(restReportPreview(restBrokenPreview($this->repository->fresh())))->toBeNull()
        ->and(YakTask::count())->toBe(0);
})->with(['preview_repair_enabled', 'deployments_enabled']);

it('starts nothing while the job is turned off, and says so', function () {
    app(BuiltInAutomations::class)->switch(BuiltInAutomation::PreviewRepairs, false);

    expect(restReportPreview(restBrokenPreview($this->repository)))->toBeNull()
        ->and(YakTask::count())->toBe(0)
        ->and(Observation::where('kind', 'preview_repair.turned_off')->exists())->toBeTrue();
});

it('resolves the preview recipe before it locks the repository', function () {
    $resolver = Mockery::mock(PreviewManifestResolver::class);
    $levels = [];
    $resolver->shouldReceive('manifestFor')->andReturnUsing(function () use (&$levels) {
        $levels[] = DB::transactionLevel();

        return ['port' => 8090];
    });
    $this->app->instance(PreviewManifestResolver::class, $resolver);
    $base = DB::transactionLevel();

    restReportPreview(restBrokenPreview($this->repository));

    expect($levels)->toBe([$base]);
});

it('queues the report when a preview turns failed, and the job reports it', function () {
    $deployment = BranchDeployment::factory()->for($this->repository)->starting()->create();

    $deployment->update(['status' => DeploymentStatus::Failed, 'failure_reason' => 'deploy: boom']);

    Queue::assertPushed(ReportPreviewFailureJob::class, fn (ReportPreviewFailureJob $job) => $job->deploymentId === $deployment->id);

    app()->call([new ReportPreviewFailureJob($deployment->id), 'handle']);

    expect(PreviewRepair::sole()->deployments->sole()->id)->toBe($deployment->id);
});

it('reports a failed refresh of a preview that keeps running', function () {
    $deployment = BranchDeployment::factory()->for($this->repository)->running()->create();
    $manager = Mockery::mock(DeploymentContainerManager::class);
    $manager->shouldReceive('applyCheckoutRefresh')->andThrow(new RuntimeException('Command failed in container x (phase=refresh): exit 1'));

    expect(fn () => (new UpdateDeploymentJob($deployment->id, 'newsha'))->handle($manager))->toThrow(RuntimeException::class);

    Queue::assertPushed(ReportPreviewFailureJob::class, fn (ReportPreviewFailureJob $job) => $job->deploymentId === $deployment->id
        && str_contains((string) $job->exceptionMessage, 'exit 1')
        && $job->commitSha === 'newsha');
    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Running);
});
