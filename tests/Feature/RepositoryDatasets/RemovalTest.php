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
    Queue::assertPushedOn('yak-deployments', RemoveDatasetDataJob::class, fn (RemoveDatasetDataJob $job) => $job->volumeName === 'yak-data-1-demo' && $job->snapshotNames === ['20261201-000000']);
});

it('queues nothing without a dataset, or when the delete is stopped', function (bool $hasDataset) {
    Queue::fake();
    $repository = Repository::factory()->create();
    if ($hasDataset) {
        Dataset::factory()->command()->create(['repository_id' => $repository->id]);
        Repository::deleting(fn () => false);
    }

    $repository->delete();

    Queue::assertNotPushed(RemoveDatasetDataJob::class);
    expect(Dataset::count())->toBe($hasDataset ? 1 : 0);
})->with([false, true]);

it('removes the data sandbox, then the snapshots, then the volume, and tries again in ten minutes while it is in use', function (bool $isInUse) {
    Process::fake(fn ($process) => $isInUse && $process->command === ['incus', 'storage', 'volume', 'delete', 'tank', 'yak-data-1-demo']
        ? Process::result(errorOutput: 'Error: Custom volume is still in use', exitCode: 1)
        : Process::result());
    $job = (new RemoveDatasetDataJob('yak-data-1-demo', ['v1', 'v2']))->withFakeQueueInteractions();

    $job->handle(app(DatasetVolumes::class), app(DatasetSandbox::class));

    expect(array_values(array_filter(ranProcessCommands(), fn (string $command): bool => str_contains($command, 'delete'))))->toBe([
        'incus delete --force yak-data-1-demo',
        'incus storage volume snapshot delete tank yak-data-1-demo v1',
        'incus storage volume snapshot delete tank yak-data-1-demo v2',
        'incus storage volume delete tank yak-data-1-demo',
    ]);
    $isInUse ? $job->assertReleased(600) : $job->assertNotReleased();
})->with([false, true]);

it('retries with a growing wait and logs an error that names the volume when it gives up', function () {
    Log::shouldReceive('channel')->with('yak')->andReturnSelf();
    Log::shouldReceive('error')->once()->withArgs(fn (string $message, array $context) => $context === ['volume' => 'yak-data-1-demo', 'error' => 'boom'] && str_contains($message, 'by hand'));
    $job = new RemoveDatasetDataJob('yak-data-1-demo', []);

    $job->failed(new RuntimeException('boom'));

    expect([$job->tries, $job->backoff])->toBe([12, [60, 300, 600]]);
});
