<?php

use App\Jobs\RemoveDatasetDataJob;
use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Models\Repository;
use App\Models\User;
use App\Services\Datasets\DatasetSandbox;
use App\Services\Datasets\DatasetVolumes;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config(['yak.sandbox.incus_pool' => 'tank']);
});

it('queues the removal of the data when a repository is deleted, and drops the rows', function () {
    Queue::fake();
    linkGitHubPerson();
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    $repository = Repository::factory()->create(['slug' => 'demo']);
    $dataset = Dataset::factory()->command()->create(['repository_id' => $repository->id, 'volume_name' => 'yak-data-1-demo']);
    DatasetVersion::factory()->create(['dataset_id' => $dataset->id, 'version' => '20261201-000000']);

    $this->delete(route('repos.destroy', $repository))->assertRedirect(route('repos'));

    expect(Dataset::count())->toBe(0);
    Queue::assertPushed(RemoveDatasetDataJob::class, fn (RemoveDatasetDataJob $job) => $job->volumeName === 'yak-data-1-demo' && $job->snapshotNames === ['20261201-000000']);
});

it('queues nothing for a repository without a dataset', function () {
    Queue::fake();

    Repository::factory()->create()->delete();

    Queue::assertNotPushed(RemoveDatasetDataJob::class);
});

it('removes the data sandbox, the snapshots and the volume', function () {
    Process::fake();

    (new RemoveDatasetDataJob('yak-data-1-demo', ['v1', 'v2']))->handle(app(DatasetVolumes::class), app(DatasetSandbox::class));

    Process::assertRan(fn ($process) => $process->command === ['incus', 'delete', '--force', 'yak-data-1-demo']);
    Process::assertRan(fn ($process) => $process->command === ['incus', 'storage', 'volume', 'snapshot', 'delete', 'tank', 'yak-data-1-demo', 'v1']);
    Process::assertRan(fn ($process) => $process->command === ['incus', 'storage', 'volume', 'snapshot', 'delete', 'tank', 'yak-data-1-demo', 'v2']);
    Process::assertRan(fn ($process) => $process->command === ['incus', 'storage', 'volume', 'delete', 'tank', 'yak-data-1-demo']);
});

it('leaves a volume that a running sandbox still has attached and tries again later', function () {
    Process::fake(fn ($process) => in_array('volume', $process->command, true) && in_array('delete', $process->command, true) && ! in_array('snapshot', $process->command, true)
        ? Process::result(errorOutput: 'Error: Custom volume is still in use', exitCode: 1)
        : Process::result());
    $job = Mockery::mock(RemoveDatasetDataJob::class . '[release]', ['yak-data-1-demo', []]);
    $job->shouldReceive('release')->once();

    $job->handle(app(DatasetVolumes::class), app(DatasetSandbox::class));
});

it('queues nothing when the delete itself is stopped', function () {
    Queue::fake();
    $repository = Repository::factory()->create();
    Dataset::factory()->command()->create(['repository_id' => $repository->id]);
    Repository::deleting(fn () => false);

    expect($repository->delete())->toBeFalse();

    Queue::assertNothingPushed();
    expect(Dataset::count())->toBe(1);
});

it('retries with a growing wait and logs an error naming the volume when it gives up', function () {
    Log::shouldReceive('channel')->with('yak')->andReturnSelf();
    Log::shouldReceive('error')->once()->withArgs(fn (string $message, array $context) => $context['volume'] === 'yak-data-1-demo' && str_contains($message, 'by hand'));

    $job = new RemoveDatasetDataJob('yak-data-1-demo', []);
    $job->failed(new RuntimeException('boom'));

    expect($job->backoff)->toBe([60, 300, 600]);
});
