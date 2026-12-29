<?php

use App\Enums\DatasetStatus;
use App\Enums\DatasetUpdateStatus;
use App\Enums\DatasetVersionStatus;
use App\Models\Dataset;
use App\Models\DatasetUpdate;
use App\Models\DatasetVersion;
use App\Models\Repository;
use App\Services\Datasets\DatasetSandbox;
use App\Services\Datasets\DatasetUpdates;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeDatasetSandbox;

/** One enabled command dataset with a data sandbox that only records what it was asked. */
function dataUpdateWorld(): void
{
    $test = test();
    Queue::fake();
    config([
        'yak.sandbox.incus_pool' => 'tank',
        'yak.datasets.fetch_timeout_minutes' => 720,
        'yak.threads.pool_watermark_percent' => 80,
    ]);
    putenv('YAK_DATASET_SECRET_STORE_USERNAME=store-user');
    putenv('YAK_DATASET_SECRET_STORE_PASSWORD=store-pass-9');
    dataUpdateConfig();

    $test->repository = Repository::factory()->create(['slug' => 'acme-app', 'github_full_name' => 'acme/app']);
    $test->dataset = Dataset::factory()->command()->enabled()->create([
        'repository_id' => $test->repository->id,
        'volume_name' => 'yak-data-acme-app',
        'secret_names' => ['STORE_USERNAME', 'STORE_PASSWORD'],
        'approved_secret_names' => ['STORE_PASSWORD', 'STORE_USERNAME'],
        'size_cap_gb' => 900,
        'check_every_hours' => 24,
    ]);
    $test->sandbox = new FakeDatasetSandbox;
    app()->instance(DatasetSandbox::class, $test->sandbox);
    dataUpdateIncus();
}

function dataUpdateForgetLogins(): void
{
    putenv('YAK_DATASET_SECRET_STORE_USERNAME');
    putenv('YAK_DATASET_SECRET_STORE_PASSWORD');
}

function dataUpdateConfig(string $secrets = 'STORE_USERNAME, STORE_PASSWORD', int $sizeGb = 900): void
{
    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: acme data\n  mount_path: /data/geo\n  command: .yak/data.sh\n  secrets: [{$secrets}]\n  size_gb: {$sizeGb}\n"]);
}

function dataUpdateStoreConfig(): void
{
    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: acme data\n  mount_path: /data/geo\n  prefix: data/acme\n  version_key: data/acme/CURRENT\n"]);
}

/** Incus with 84 GB free and 4096 bytes on the volume. A command that holds `$failing` fails with `$error`. */
function dataUpdateIncus(?string $failing = null, string $error = 'Error: busy'): void
{
    Process::fake(function (PendingProcess $process) use ($failing, $error) {
        $command = implode(' ', (array) $process->command);

        return match (true) {
            $failing !== null && str_contains($command, $failing) => Process::result('', $error, 1),
            str_contains($command, 'incus query') => Process::result('{"usage":{"total":0,"used":4096}}'),
            str_contains($command, 'storage info') => Process::result('space used: ' . 916 * 1024 ** 3 . "\ntotal space: " . 1000 * 1024 ** 3 . "\n"),
            default => Process::result(),
        };
    });
}

/** How many commands that ran hold the text. */
function dataUpdateRan(string $needle): int
{
    return count(array_filter(ranProcessCommands(), fn (string $command): bool => str_contains($command, $needle)));
}

function dataUpdateAdvance(): Dataset
{
    app(DatasetUpdates::class)->advance(test()->dataset->fresh());

    return test()->dataset->fresh();
}

/**
 * The dataset has a current version, as after an earlier update.
 *
 * @param  list<string>|null  $held
 */
function dataUpdatePublished(?string $fingerprint = 'fingerprint-0', string $name = '20261201-030000', ?array $held = []): DatasetVersion
{
    $version = DatasetVersion::factory()->create([
        'dataset_id' => test()->dataset->id, 'version' => $name, 'status' => DatasetVersionStatus::Ready,
        'fingerprint' => $fingerprint, 'held_versions' => $held, 'fetched_at' => now(),
    ]);
    test()->dataset->update(['current_version_id' => $version->id, 'status' => DatasetStatus::Ready]);

    return $version;
}

/** @param array<string, mixed> $attributes */
function dataUpdateRow(array $attributes = [], DatasetUpdateStatus $status = DatasetUpdateStatus::Running): DatasetUpdate
{
    return DatasetUpdate::factory()->create($attributes + [
        'dataset_id' => test()->dataset->id, 'status' => $status, 'sandbox_name' => 'yak-data-acme-app', 'wanted_versions' => [],
    ]);
}
