<?php

use App\DataTransferObjects\DatasetUnitState;
use App\Enums\DatasetUpdateStatus;
use App\Enums\DatasetVersionStatus;
use App\Models\BranchDeployment;
use App\Models\Dataset;
use App\Models\Repository;
use App\Models\Thread;
use App\Services\Datasets\DatasetClones;
use App\Services\Datasets\DatasetSandbox;
use App\Services\Datasets\DatasetUpdates;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeDatasetSandbox;

beforeEach(function () {
    Queue::fake();
    config(['yak.sandbox.incus_pool' => 'tank', 'yak.threads.pool_watermark_percent' => 80]);
    putenv('YAK_DATASET_SECRET_DATA_TOKEN=token-value-1');
    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: demo\n  mount_path: /data/geo\n  command: .yak/data.sh\n  secrets: [DATA_TOKEN]\n"]);
    $this->repository = Repository::factory()->create(['slug' => 'demo']);
    $this->sandbox = new FakeDatasetSandbox;
    app()->instance(DatasetSandbox::class, $this->sandbox);
    Process::fake();
});

afterEach(fn () => putenv('YAK_DATASET_SECRET_DATA_TOKEN'));

/** Runs one whole update that ends with the given fingerprint. */
function runUpdate(Dataset $dataset, string $at, string $fingerprint): void
{
    test()->travelTo($at);
    Dataset::whereKey($dataset->id)->update(['next_check_at' => now()->subMinute()]);
    $updates = app(DatasetUpdates::class);
    test()->sandbox->unit = DatasetUnitState::Running;
    $updates->advance($dataset->fresh());
    test()->sandbox->unit = DatasetUnitState::Succeeded;
    test()->sandbox->fingerprint = $fingerprint;
    $updates->advance($dataset->fresh());
}

it('updates, clones, swaps versions and retires the old snapshot', function () {
    $updates = app(DatasetUpdates::class);
    $clones = app(DatasetClones::class);
    $dataset = $updates->sync($this->repository);
    expect($updates->enable($dataset, null, $dataset->secret_names ?? [], $dataset->declared_size_gb))->toBeNull();

    runUpdate($dataset, '2026-12-14 03:00:00', 'one');
    $v1 = $dataset->fresh()->currentVersion;
    $threadA = Thread::factory()->create(['repo' => 'demo']);
    $preview = BranchDeployment::factory()->create(['repository_id' => $this->repository->id]);
    $cloneA = $clones->attach($threadA, $this->repository, 'yak-thread-a');
    $clonePreview = $clones->attach($preview, $this->repository, 'deploy-p');

    runUpdate($dataset, '2026-12-14 09:00:00', 'two');
    $v2 = $dataset->fresh()->currentVersion;
    $threadB = Thread::factory()->create(['repo' => 'demo']);
    $cloneB = $clones->attach($threadB, $this->repository, 'yak-thread-b');

    expect($v1->version)->toBe('20261214-030000')
        ->and($v2->version)->toBe('20261214-090000')
        ->and($cloneA->dataset_version_id)->toBe($v1->id)
        ->and($clonePreview->dataset_version_id)->toBe($v1->id)
        ->and($cloneB->dataset_version_id)->toBe($v2->id);

    runUpdate($dataset, '2026-12-14 15:00:00', 'three');
    expect($dataset->updates()->latest('id')->first()->status)->toBe(DatasetUpdateStatus::Changed)
        ->and($v1->fresh()->status)->toBe(DatasetVersionStatus::Ready)
        ->and($v2->fresh()->status)->toBe(DatasetVersionStatus::Ready);

    $clones->destroyFor($threadA);
    expect($v1->fresh()->status)->toBe(DatasetVersionStatus::Ready);
    $clones->destroyFor($preview);

    expect($v1->fresh()->status)->toBe(DatasetVersionStatus::Retired);
    Process::assertRan(fn (PendingProcess $process) => implode(' ', (array) $process->command) === "incus storage volume snapshot delete tank {$dataset->volume_name} 20261214-030000");
    foreach (ranProcesses() as $process) {
        expect(implode(' ', (array) $process->command))->not->toContain('token-value-1');
    }
});
