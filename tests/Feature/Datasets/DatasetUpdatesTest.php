<?php

use App\DataTransferObjects\DatasetUnitState;
use App\Enums\DatasetStatus;
use App\Enums\DatasetUpdateStatus;
use App\Enums\DatasetVersionStatus;
use App\Enums\GitHubVisibility;
use App\Exceptions\DatasetCommandFailed;
use App\Jobs\AdvanceDatasetJob;
use App\Mail\DatasetProblemMail;
use App\Models\Dataset;
use App\Models\DatasetClone;
use App\Models\DatasetUpdate;
use App\Models\DatasetVersion;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Datasets\DatasetClones;
use App\Services\Datasets\DatasetSandbox;
use App\Services\Datasets\DatasetUpdates;
use App\Services\Datasets\DatasetVolumes;
use App\Services\IncusSandboxManager;
use App\Services\Threads\Contracts\SandboxManager;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Support\FakeDatasetSandbox;

beforeEach(function () {
    Sleep::fake();
    Queue::fake();
    config([
        'yak.sandbox.incus_pool' => 'tank',
        'yak.datasets.fetch_timeout_minutes' => 720,
        'yak.threads.pool_watermark_percent' => 80,
    ]);
    putenv('YAK_DATASET_SECRET_STORE_USERNAME=store-user');
    putenv('YAK_DATASET_SECRET_STORE_PASSWORD=store-pass-9');
    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: acme data\n  mount_path: /data/geo\n  command: .yak/data.sh\n  secrets: [STORE_USERNAME, STORE_PASSWORD]\n  size_gb: 900\n"]);

    $this->repository = Repository::factory()->create(['slug' => 'acme-app', 'github_full_name' => 'acme/app']);
    $this->dataset = Dataset::factory()->command()->enabled()->create([
        'repository_id' => $this->repository->id,
        'volume_name' => 'yak-data-acme-app',
        'secret_names' => ['STORE_USERNAME', 'STORE_PASSWORD'],
        'approved_secret_names' => ['STORE_PASSWORD', 'STORE_USERNAME'],
        'size_cap_gb' => 900,
        'check_every_hours' => 24,
    ]);
    $this->sandbox = new FakeDatasetSandbox;
    app()->instance(DatasetSandbox::class, $this->sandbox);
    $this->updates = fn () => app(DatasetUpdates::class);
    $this->advance = fn () => app(DatasetUpdates::class)->advance($this->dataset->fresh());
    Process::fake(fn (PendingProcess $process) => match (true) {
        in_array('query', (array) $process->command, true) => Process::result('{"usage":{"total":0,"used":4096}}'),
        in_array('info', (array) $process->command, true) => Process::result('space used: ' . 916 * 1024 ** 3 . "\ntotal space: " . 1000 * 1024 ** 3 . "\n"),
        default => Process::result(),
    });
});

afterEach(function () {
    putenv('YAK_DATASET_SECRET_STORE_USERNAME');
    putenv('YAK_DATASET_SECRET_STORE_PASSWORD');
});

/** The dataset has a published version, as after an earlier update. */
function publishedVersion(Dataset $dataset, string $fingerprint = 'fingerprint-0', string $name = '20261201-030000'): DatasetVersion
{
    $version = DatasetVersion::factory()->create([
        'dataset_id' => $dataset->id, 'version' => $name, 'status' => DatasetVersionStatus::Ready,
        'fingerprint' => $fingerprint, 'held_versions' => [], 'fetched_at' => now(),
    ]);
    $dataset->update(['current_version_id' => $version->id, 'status' => DatasetStatus::Ready]);

    return $version;
}

function activeUpdate(Dataset $dataset, DatasetUpdateStatus $status = DatasetUpdateStatus::Running, array $attributes = []): DatasetUpdate
{
    return DatasetUpdate::factory()->create(['dataset_id' => $dataset->id, 'status' => $status, 'sandbox_name' => 'yak-data-acme-app', 'wanted_versions' => []] + $attributes);
}

function ranMatching(string $needle): int
{
    return count(array_filter(ranProcessCommands(), fn (string $command): bool => str_contains($command, $needle)));
}

it('writes the login names on every sync, also for the S3 form', function () {
    $this->dataset->update(['secret_names' => null]);

    ($this->updates)()->sync($this->repository);
    expect($this->dataset->fresh()->secret_names)->toBe(['STORE_USERNAME', 'STORE_PASSWORD']);

    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: acme data\n  mount_path: /data/geo\n  prefix: data/acme\n  version_key: data/acme/CURRENT\n"]);
    $dataset = ($this->updates)()->sync($this->repository);

    expect($dataset->secret_names)->toBe(['S3 store (data/acme)'])
        ->and($dataset->command)->toBeNull()
        ->and(($this->updates)()->sync(Repository::factory()->create()))->not->toBeNull();

    fakeYakFiles(['config.yml' => "version: 1\n"]);
    expect(($this->updates)()->sync($this->repository))->toBeNull();
});

it('starts an update and returns while the command runs', function () {
    ($this->advance)();

    $update = $this->dataset->updates()->sole();
    expect($this->sandbox->calls)->toBe(['create', 'start'])
        ->and($update->status)->toBe(DatasetUpdateStatus::Running)
        ->and($update->commit_sha)->toBe(str_repeat('a', 40))
        ->and($update->sandbox_name)->toBe('yak-data-acme-app')
        ->and($update->wanted_versions)->toBe([])
        ->and($this->dataset->fresh()->status)->toBe(DatasetStatus::Fetching);
});

it('stores progress and starts nothing while the command runs', function () {
    ($this->advance)();
    $this->sandbox->tail = 'file 3 of 9 with store-pass-9';
    $this->sandbox->calls = [];

    ($this->advance)();

    $update = $this->dataset->updates()->sole();
    expect($this->sandbox->calls)->toBe(['state', 'outputTail'])
        ->and($update->downloaded_bytes)->toBe(4096)
        ->and($update->output_tail)->toBe('file 3 of 9 with [redacted]')
        ->and($update->status)->toBe(DatasetUpdateStatus::Running);
});

it('publishes new data in order: fingerprint, stop, delete the sandbox, snapshot, rows', function () {
    $this->travelTo('2026-12-14 03:00:00');
    $this->dataset->update(['next_check_at' => now()->subMinute()]);
    $old = publishedVersion($this->dataset);
    ($this->advance)();
    $this->sandbox->unit = DatasetUnitState::Succeeded;
    $this->sandbox->calls = [];
    Process::fake(function (PendingProcess $process) {
        if (str_contains(implode(' ', (array) $process->command), 'snapshot create')) {
            $this->sandbox->calls[] = 'snapshot';
        }

        return Process::result();
    });

    ($this->advance)();

    $dataset = $this->dataset->fresh();
    $version = $dataset->currentVersion;
    expect(array_values(array_diff($this->sandbox->calls, ['state', 'outputTail'])))->toBe(['fingerprint', 'stop', 'remove', 'snapshot'])
        ->and($version->version)->toBe('20261214-030000')
        ->and($version->fingerprint)->toBe('fingerprint-1')
        ->and($version->status)->toBe(DatasetVersionStatus::Ready)
        ->and($old->fresh()->status)->toBe(DatasetVersionStatus::Retired)
        ->and($dataset->updates()->sole()->status)->toBe(DatasetUpdateStatus::Changed)
        ->and($dataset->updates()->sole()->sandbox_name)->toBeNull()
        ->and($dataset->checked_at->toDateTimeString())->toBe('2026-12-14 03:00:00')
        ->and($dataset->next_check_at->toDateTimeString())->toBe('2026-12-15 03:00:00')
        ->and($dataset->failed_attempts)->toBe(0);
    Process::assertRan(fn (PendingProcess $process) => implode(' ', (array) $process->command) === 'incus storage volume snapshot create tank yak-data-acme-app 20261214-030000');
});

it('takes no snapshot when the files and versions are the same', function () {
    publishedVersion($this->dataset, 'fingerprint-1');
    $this->dataset->update(['failed_attempts' => 2]);
    ($this->advance)();
    $this->sandbox->unit = DatasetUnitState::Succeeded;
    $this->sandbox->calls = [];

    ($this->advance)();

    $dataset = $this->dataset->fresh();
    expect($dataset->updates()->sole()->status)->toBe(DatasetUpdateStatus::Unchanged)
        ->and($this->sandbox->calls)->toContain('remove')->not->toContain('stop')
        ->and($dataset->checked_at)->not->toBeNull()
        ->and($dataset->failed_attempts)->toBe(0)
        ->and($dataset->versions()->count())->toBe(1);
    Process::assertNotRan(fn (PendingProcess $process) => str_contains(implode(' ', (array) $process->command), 'snapshot create'));
});

it('publishes when only the held versions changed', function () {
    $version = publishedVersion($this->dataset, 'fingerprint-1');
    $version->update(['held_versions' => ['1441']]);
    ($this->advance)();
    $this->sandbox->unit = DatasetUnitState::Succeeded;

    ($this->advance)();

    expect($this->dataset->updates()->sole()->status)->toBe(DatasetUpdateStatus::Changed)
        ->and($this->dataset->fresh()->current_version_id)->not->toBe($version->id);
});

it('fails an empty folder and keeps the current snapshot', function () {
    $version = publishedVersion($this->dataset);
    ($this->advance)();
    $this->sandbox->unit = DatasetUnitState::Succeeded;
    $this->sandbox->fingerprint = null;

    ($this->advance)();

    $update = $this->dataset->updates()->sole();
    expect($update->status)->toBe(DatasetUpdateStatus::Failed)
        ->and($update->error)->toBe('The command finished, but the folder is empty.')
        ->and($this->dataset->fresh()->current_version_id)->toBe($version->id)
        ->and($this->sandbox->count('remove'))->toBe(1);
    Process::assertNotRan(fn (PendingProcess $process) => str_contains(implode(' ', (array) $process->command), 'snapshot create'));
});

it('ends a failed, timed out or lost command with a sentence, keeps the data and backs off', function (DatasetUnitState $unit, DatasetUpdateStatus $status, string $sentence) {
    $this->travelTo('2026-12-14 03:00:00');
    $version = publishedVersion($this->dataset);
    $this->sandbox->tail = 'exit with store-pass-9';
    $expected = ['2026-12-14 03:10:00', '2026-12-14 04:00:00', '2026-12-15 03:00:00'];

    foreach ($expected as $attempt => $nextCheck) {
        Dataset::whereKey($this->dataset->id)->update(['next_check_at' => now()->subMinute()]);
        $this->sandbox->unit = DatasetUnitState::Running;
        ($this->advance)();
        $this->sandbox->unit = $unit;
        ($this->advance)();

        $dataset = $this->dataset->fresh();
        expect($dataset->next_check_at->toDateTimeString())->toBe($nextCheck)
            ->and($dataset->failed_attempts)->toBe($attempt + 1)
            ->and($dataset->current_version_id)->toBe($version->id)
            ->and($dataset->status)->toBe(DatasetStatus::Ready);
    }

    $update = $this->dataset->updates()->latest('id')->first();
    expect($update->status)->toBe($status)
        ->and($update->error)->toBe($sentence)
        ->and($update->sandbox_name)->toBeNull()
        ->and($this->sandbox->count('remove'))->toBe(3)
        ->and($update->output_tail)->toBe($unit === DatasetUnitState::Lost ? null : 'exit with [redacted]');

    Dataset::whereKey($this->dataset->id)->update(['next_check_at' => now()->subMinute()]);
    $this->sandbox->unit = DatasetUnitState::Running;
    ($this->advance)();
    $this->sandbox->unit = DatasetUnitState::Succeeded;
    ($this->advance)();

    expect($this->dataset->fresh()->failed_attempts)->toBe(0);
})->with([
    'failed' => [DatasetUnitState::Failed, DatasetUpdateStatus::Failed, 'The command stopped with an error.'],
    'timed out' => [DatasetUnitState::TimedOut, DatasetUpdateStatus::TimedOut, 'The command ran longer than 720 minutes.'],
    'lost' => [DatasetUnitState::Lost, DatasetUpdateStatus::Lost, 'The sandbox stopped before the command ended.'],
]);

it('retries now without losing the count', function () {
    $this->dataset->update(['next_check_at' => now()->addHours(5), 'failed_attempts' => 2]);

    ($this->updates)()->retryNow($this->dataset);

    expect($this->dataset->fresh()->next_check_at->lte(now()))->toBeTrue()
        ->and($this->dataset->fresh()->failed_attempts)->toBe(2);
    Queue::assertPushed(AdvanceDatasetJob::class, fn (AdvanceDatasetJob $job) => $job->datasetId === $this->dataset->id);
});

it('ends a row that stayed in Starting as failed, with the normal backoff, and does not start it again', function () {
    $this->travelTo('2026-12-14 03:00:00');
    $stale = activeUpdate($this->dataset, DatasetUpdateStatus::Starting, ['started_at' => now()->subMinutes(2)]);

    ($this->advance)();

    expect($this->sandbox->calls)->toBe(['remove'])
        ->and($stale->fresh()->status)->toBe(DatasetUpdateStatus::Failed)
        ->and($stale->fresh()->error)->toBe('The data sandbox could not be started in time.')
        ->and($stale->fresh()->sandbox_name)->toBeNull()
        ->and($this->dataset->fresh()->next_check_at->toDateTimeString())->toBe('2026-12-14 03:10:00')
        ->and($this->dataset->updates()->count())->toBe(1);
});

it('keeps a Running row when the state is not answered, and ends it past the limit plus 30 minutes', function () {
    $update = activeUpdate($this->dataset, attributes: ['started_at' => now()->subMinutes(749)]);
    $this->sandbox->failures['state'] = DatasetCommandFailed::for('read download state', 1, 'Failed to connect to bus');

    ($this->advance)();
    expect($update->fresh()->status)->toBe(DatasetUpdateStatus::Running)
        ->and($this->sandbox->count('remove'))->toBe(0);

    $update->update(['started_at' => now()->subMinutes(751)]);
    ($this->advance)();

    expect($update->fresh()->status)->toBe(DatasetUpdateStatus::TimedOut)
        ->and($this->sandbox->count('remove'))->toBe(1)
        ->and($this->dataset->fresh()->failed_attempts)->toBe(1);
});

it('ends an update as failed when a command of the sandbox fails and tries the clean-up again later', function () {
    $this->sandbox->failures['create'] = DatasetCommandFailed::for('copy', 1, 'no space left with store-pass-9');
    $this->sandbox->failures['remove'] = DatasetCommandFailed::for('delete', 1, 'busy');

    ($this->advance)();

    $update = $this->dataset->updates()->sole();
    expect($update->status)->toBe(DatasetUpdateStatus::Failed)
        ->and($update->error)->toBe('The data sandbox could not be started.')
        ->and($update->output_tail)->toContain('no space left')->not->toContain('store-pass-9')
        ->and($update->sandbox_name)->toBe('yak-data-acme-app');

    unset($this->sandbox->failures['remove']);
    $this->dataset->update(['next_check_at' => now()->addHour()]);
    $this->sandbox->calls = [];
    ($this->advance)();
    expect($this->sandbox->calls)->toBe([]);

    DatasetUpdate::whereKey($update->id)->update(['updated_at' => now()->subMinutes(11)]);
    ($this->advance)();

    expect($this->sandbox->calls)->toBe(['remove'])
        ->and($update->fresh()->sandbox_name)->toBeNull();
});

it('ends an update as failed when the sandbox cannot be prepared for another reason', function () {
    $this->sandbox->failures['start'] = new RuntimeException('The login STORE_PASSWORD contains a line break.');

    ($this->advance)();

    $update = $this->dataset->updates()->sole();
    expect($update->status)->toBe(DatasetUpdateStatus::Failed)
        ->and($update->output_tail)->toBe('The login STORE_PASSWORD contains a line break.')
        ->and($this->dataset->fresh()->failed_attempts)->toBe(1);
});

it('calls Incus for an idle dataset only when a container can be left', function () {
    $this->dataset->update(['next_check_at' => now()->addHour()]);

    ($this->advance)();

    expect($this->sandbox->calls)->toBe([]);
    Process::assertNothingRan();
});

it('does not start above the watermark and says how much is free', function () {
    app(SandboxManager::class)->poolPercent = 84.0;

    ($this->advance)();

    expect($this->sandbox->calls)->toBe([])
        ->and($this->dataset->fresh()->pause_reason)->toBe('Updates are paused: the server has 84 GB free.')
        ->and($this->dataset->updates()->count())->toBe(0);

    app(SandboxManager::class)->poolPercent = 60.0;
    ($this->advance)();

    expect($this->dataset->fresh()->pause_reason)->toBeNull()
        ->and($this->sandbox->calls)->toBe(['create', 'start']);
});

it('clears a pause by itself even when the dataset is not due', function () {
    $this->dataset->update(['next_check_at' => now()->addHours(3), 'pause_reason' => 'Updates are paused: the server has 84 GB free.']);

    ($this->advance)();

    expect($this->dataset->fresh()->pause_reason)->toBeNull()
        ->and($this->sandbox->calls)->toBe([]);
});

it('stops a running update that crosses the watermark and waits 30 minutes before the next try', function () {
    $this->travelTo('2026-12-14 03:00:00');
    ($this->advance)();
    app(SandboxManager::class)->poolPercent = 85.0;
    $this->sandbox->calls = [];

    ($this->advance)();

    $dataset = $this->dataset->fresh();
    expect($this->sandbox->count('remove'))->toBe(1)
        ->and($dataset->updates()->sole()->status)->toBe(DatasetUpdateStatus::Failed)
        ->and($dataset->pause_reason)->toBe('Updates are paused: the server has 84 GB free.')
        ->and($dataset->failed_attempts)->toBe(0)
        ->and($dataset->next_check_at->toDateTimeString())->toBe('2026-12-14 03:30:00');

    $this->sandbox->calls = [];
    ($this->advance)();
    expect($this->sandbox->calls)->toBe([])
        ->and($this->dataset->fresh()->pause_reason)->not->toBeNull();

    app(SandboxManager::class)->poolPercent = 50.0;
    ($this->advance)();
    expect($this->dataset->fresh()->pause_reason)->toBeNull()
        ->and($this->sandbox->calls)->toBe([]);
});

it('stores a sentence instead of starting', function (Closure $arrange, string $sentence) {
    $arrange($this);

    ($this->advance)();

    expect($this->dataset->fresh()->pause_reason)->toBe($sentence)
        ->and($this->sandbox->calls)->toBe([])
        ->and($this->dataset->updates()->count())->toBe(0);
})->with([
    'public repository with a login' => [fn ($test) => $test->repository->update(['github_visibility' => GitHubVisibility::Public]), 'A public repository cannot use a login for its data.'],
    'login missing here' => [fn () => putenv('YAK_DATASET_SECRET_STORE_PASSWORD'), 'This server has no value for STORE_PASSWORD.'],
    'S3 form without a store' => [function ($test) {
        fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: acme data\n  mount_path: /data/geo\n  prefix: data/acme\n  version_key: data/acme/CURRENT\n"]);
        $test->dataset->update(['approved_secret_names' => ['S3 store (data/acme)'], 'size_cap_gb' => null]);
        config(['yak.datasets.s3' => ['endpoint' => '', 'region' => 'us-east-1', 'bucket' => '', 'access_key' => '', 'secret' => '', 'use_path_style_endpoint' => true]]);
    }, 'This server has no value for YAK_DATASETS_S3_ENDPOINT, YAK_DATASETS_S3_BUCKET, YAK_DATASETS_S3_ACCESS_KEY, YAK_DATASETS_S3_SECRET.'],
]);

it('stops an active update and starts nothing when the block needs a new yes', function (Closure $arrange) {
    $update = activeUpdate($this->dataset);
    $arrange($this);

    ($this->advance)();

    expect($update->fresh()->status)->toBe(DatasetUpdateStatus::Failed)
        ->and($this->sandbox->calls)->toBe(['remove']);

    $this->sandbox->calls = [];
    ($this->advance)();
    expect($this->sandbox->calls)->toBe([]);
})->with([
    'a login was added' => [fn () => fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: acme data\n  mount_path: /data/geo\n  command: .yak/data.sh\n  secrets: [STORE_USERNAME, STORE_PASSWORD, EXTRA]\n  size_gb: 900\n"])],
    'the size grew' => [fn () => fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: acme data\n  mount_path: /data/geo\n  command: .yak/data.sh\n  secrets: [STORE_USERNAME, STORE_PASSWORD]\n  size_gb: 1200\n"])],
    'the block is gone' => [fn () => fakeYakFiles(['config.yml' => "version: 1\n"])],
    'the repository became public' => [fn ($test) => $test->repository->update(['github_visibility' => GitHubVisibility::Public])],
]);

it('disables by changing rows only, then the next step stops the update and keeps the data', function () {
    $version = publishedVersion($this->dataset);
    $update = activeUpdate($this->dataset);

    ($this->updates)()->disable($this->dataset);

    expect($this->sandbox->calls)->toBe([])
        ->and($update->fresh()->status)->toBe(DatasetUpdateStatus::Running);
    Queue::assertPushed(AdvanceDatasetJob::class);

    ($this->advance)();

    expect($this->sandbox->calls)->toBe(['remove'])
        ->and($update->fresh()->status)->toBe(DatasetUpdateStatus::Failed)
        ->and($this->dataset->fresh()->current_version_id)->toBe($version->id)
        ->and($this->dataset->fresh()->isEnabled())->toBeFalse();
});

it('enables with what the row asks for now and makes the dataset due', function () {
    $this->dataset->update(['enabled_at' => null, 'approved_secret_names' => null, 'size_cap_gb' => null, 'next_check_at' => now()->addDay()]);
    $this->dataset->update(['declared_size_gb' => 900]);

    expect(($this->updates)()->enable($this->dataset->fresh(), null, $this->dataset->secret_names ?? [], $this->dataset->declared_size_gb))->toBeNull();

    $dataset = $this->dataset->fresh();
    expect($dataset->isEnabled())->toBeTrue()
        ->and($dataset->approved_secret_names)->toBe(['STORE_USERNAME', 'STORE_PASSWORD'])
        ->and($dataset->size_cap_gb)->toBe(900)
        ->and($dataset->next_check_at->lte(now()))->toBeTrue();
    Queue::assertPushed(AdvanceDatasetJob::class);
});

it('starts an update with five snapshots still in use by sandboxes', function () {
    foreach (range(1, 5) as $number) {
        $version = DatasetVersion::factory()->create(['dataset_id' => $this->dataset->id, 'version' => "old-{$number}", 'status' => DatasetVersionStatus::Ready]);
        DatasetClone::factory()->create(['dataset_version_id' => $version->id]);
    }

    ($this->advance)();

    expect($this->sandbox->calls)->toBe(['create', 'start']);
});

it('does nothing when another call holds the lock', function () {
    $lock = Cache::lock('yak:dataset-advance:' . $this->dataset->id, 60);
    $lock->get();

    ($this->advance)();

    expect($this->sandbox->calls)->toBe([])
        ->and($this->dataset->updates()->count())->toBe(0);

    $lock->release();
});

it('keeps the newest 30 updates of a dataset', function () {
    DatasetUpdate::factory()->count(35)->create(['dataset_id' => $this->dataset->id, 'status' => DatasetUpdateStatus::Failed, 'finished_at' => now()]);
    $oldest = $this->dataset->updates()->oldest('id')->first();

    ($this->advance)();

    expect($this->dataset->updates()->count())->toBe(30)
        ->and($this->dataset->updates()->whereKey($oldest->id)->exists())->toBeFalse()
        ->and($this->dataset->activeUpdate())->not->toBeNull();
});

it('publishes after a worker was killed between the delete and the snapshot', function () {
    $this->travelTo('2026-12-14 03:00:00');
    $version = publishedVersion($this->dataset, 'fingerprint-0');
    ($this->advance)();
    $this->sandbox->unit = DatasetUnitState::Lost;
    ($this->advance)();
    expect($this->dataset->updates()->sole()->status)->toBe(DatasetUpdateStatus::Lost);

    $this->travelTo('2026-12-14 03:11:00');
    $this->sandbox->unit = DatasetUnitState::Running;
    ($this->advance)();
    $this->sandbox->unit = DatasetUnitState::Succeeded;
    ($this->advance)();

    expect($this->dataset->fresh()->currentVersion->version)->toBe('20261214-031100')
        ->and($this->dataset->fresh()->currentVersion->fingerprint)->toBe('fingerprint-1');
});

it('takes a snapshot that an earlier run left without rows', function () {
    $this->travelTo('2026-12-14 03:00:00');
    ($this->advance)();
    $this->sandbox->unit = DatasetUnitState::Succeeded;
    Process::fake(fn (PendingProcess $process) => str_contains(implode(' ', (array) $process->command), 'snapshot create')
        ? Process::result('', 'Error: Snapshot "20261214-030000" already in use', 1)
        : Process::result());

    ($this->advance)();

    expect($this->dataset->fresh()->currentVersion->version)->toBe('20261214-030000')
        ->and($this->dataset->updates()->sole()->status)->toBe(DatasetUpdateStatus::Changed);
});

it('keeps the data unchanged and fails when the snapshot cannot be taken', function () {
    $version = publishedVersion($this->dataset);
    ($this->advance)();
    $this->sandbox->unit = DatasetUnitState::Succeeded;
    Process::fake(fn (PendingProcess $process) => str_contains(implode(' ', (array) $process->command), 'snapshot create')
        ? Process::result('', 'Error: no space', 1)
        : Process::result());

    ($this->advance)();

    expect($this->dataset->fresh()->current_version_id)->toBe($version->id)
        ->and($this->dataset->updates()->sole()->status)->toBe(DatasetUpdateStatus::Failed)
        ->and($this->dataset->versions()->count())->toBe(1);
});

it('never lets a sandbox see the volume while an update runs: sandboxes clone snapshots only', function () {
    $version = publishedVersion($this->dataset);
    ($this->advance)();
    $thread = Thread::factory()->create(['repo' => 'acme-app']);

    app(DatasetClones::class)->attach($thread, $this->repository, 'yak-thread-1');

    Process::assertRan(fn (PendingProcess $process) => implode(' ', (array) $process->command) === "incus storage volume copy tank/yak-data-acme-app/{$version->version} tank/" . DatasetClone::volumeNameFor($thread));
    expect(ranMatching('volume copy tank/yak-data-acme-app tank'))->toBe(0);
});

it('lets an old fetched dataset keep its snapshot and publishes the first new update on its volume', function () {
    $this->dataset->update(['source_prefix' => 'data/acme']);
    $old = publishedVersion($this->dataset, 'fingerprint-0', 'v7');
    $old->update(['fingerprint' => null, 'held_versions' => null]);
    $thread = Thread::factory()->create(['repo' => 'acme-app']);
    app(DatasetClones::class)->attach($thread, $this->repository, 'yak-thread-1');

    ($this->advance)();
    $this->sandbox->unit = DatasetUnitState::Succeeded;
    ($this->advance)();

    $dataset = $this->dataset->fresh();
    expect($dataset->current_version_id)->not->toBe($old->id)
        ->and($old->fresh()->status)->toBe(DatasetVersionStatus::Ready);
    Process::assertRan(fn (PendingProcess $process) => str_contains(implode(' ', (array) $process->command), 'volume copy tank/yak-data-acme-app/v7'));
});

it('leaves no login value in rows, commands or the job, with the real sandbox', function () {
    app()->forgetInstance(DatasetSandbox::class);
    app()->bind(DatasetSandbox::class, fn () => new DatasetSandbox(app(DatasetVolumes::class), app(IncusSandboxManager::class)));
    Sleep::fake();
    $this->travelTo('2026-12-14 03:00:00');
    $state = 'lost';
    Process::fake(function (PendingProcess $process) use (&$state) {
        $command = implode(' ', (array) $process->command);

        return match (true) {
            str_contains($command, 'is-system-running') => Process::result("running\n"),
            str_contains($command, 'git init') => Process::result(str_repeat('b', 40) . "\n"),
            str_contains($command, 'systemctl show') => $state === 'lost' ? Process::result("LoadState=not-found\nActiveState=inactive\nSubState=dead\nResult=success\n") : Process::result($state),
            str_contains($command, 'tail -c') => Process::result('downloading as store-user with store-pass-9'),
            str_contains($command, 'sha256sum') => Process::result(str_repeat('c', 64) . "  -\n"),
            in_array('query', (array) $process->command, true) => Process::result('{"usage":{"used":1}}'),
            default => Process::result(),
        };
    });

    ($this->advance)();
    $state = "LoadState=loaded\nActiveState=active\nSubState=running\nResult=success\n";
    ($this->advance)();
    $state = "LoadState=loaded\nActiveState=active\nSubState=exited\nResult=success\n";
    ($this->advance)();

    $dump = json_encode([DB::table('datasets')->get(), DB::table('dataset_updates')->get(), DB::table('dataset_versions')->get()]);
    $jobPayload = json_encode(new AdvanceDatasetJob($this->dataset->id));
    expect($dump)->not->toContain('store-pass-9')->not->toContain('store-user')
        ->and($jobPayload)->not->toContain('store-pass-9')
        ->and($this->dataset->updates()->sole()->status)->toBe(DatasetUpdateStatus::Changed);
    foreach (ranProcesses() as $process) {
        expect(implode(' ', (array) $process->command))->not->toContain('store-pass-9')->not->toContain('store-user');
    }
    Process::assertRan(fn (PendingProcess $process) => str_contains((string) $process->input, 'store-pass-9'));
});

it('has one try, a timeout below the queue limit and one unique job per dataset', function () {
    $job = new AdvanceDatasetJob(7);

    expect($job->tries)->toBe(1)
        ->and($job->timeout)->toBe(870)
        ->and($job->queue)->toBe('yak-deployments')
        ->and($job->uniqueId())->toBe('7')
        ->and($job->uniqueFor)->toBe(900);
});

/** A row as a killed worker leaves it after the command ended well. */
function endedUpdate(Dataset $dataset, array $attributes = []): DatasetUpdate
{
    return activeUpdate($dataset, attributes: $attributes + ['fingerprint' => 'fingerprint-1', 'started_at' => now()->subMinutes(30)]);
}

it('stores the output of a successful run and the fingerprint before anything else', function () {
    ($this->advance)();
    $this->sandbox->unit = DatasetUnitState::Succeeded;
    $this->sandbox->tail = 'done with store-pass-9';

    ($this->advance)();

    $update = $this->dataset->updates()->sole();
    expect($update->output_tail)->toBe('done with [redacted]')
        ->and($update->fingerprint)->toBe('fingerprint-1')
        ->and($update->snapshot_name)->toBeNull();
});

it('publishes after a kill that left only the fingerprint, and never asks the unit or the command again', function () {
    $this->travelTo('2026-12-14 03:00:00');
    $update = endedUpdate($this->dataset);
    $this->sandbox->failures['state'] = DatasetCommandFailed::for('read download state', 1, 'Instance not found');
    $this->sandbox->failures['fingerprint'] = DatasetCommandFailed::for('fingerprint', 1, 'Instance not found');

    ($this->advance)();

    $version = $this->dataset->fresh()->currentVersion;
    expect($this->sandbox->calls)->toBe(['stop', 'remove'])
        ->and($version->version)->toBe('20261214-030000')
        ->and($version->fingerprint)->toBe('fingerprint-1')
        ->and($update->fresh()->status)->toBe(DatasetUpdateStatus::Changed)
        ->and($update->fresh()->snapshot_name)->toBeNull()
        ->and($update->fresh()->sandbox_name)->toBeNull();
});

it('takes the snapshot under the name the row stored, whatever the clock says, after a kill at any later step', function (string $snapshotOutcome) {
    $this->travelTo('2026-12-14 09:00:00');
    $update = endedUpdate($this->dataset, ['snapshot_name' => '20261214-030000']);
    Process::fake(fn (PendingProcess $process) => str_contains(implode(' ', (array) $process->command), 'snapshot create') && $snapshotOutcome === 'exists'
        ? Process::result('', 'Error: Snapshot "20261214-030000" already in use', 1)
        : Process::result());

    ($this->advance)();

    expect($this->dataset->fresh()->currentVersion->version)->toBe('20261214-030000')
        ->and($update->fresh()->status)->toBe(DatasetUpdateStatus::Changed);
    Process::assertRan(fn (PendingProcess $process) => implode(' ', (array) $process->command) === 'incus storage volume snapshot create tank yak-data-acme-app 20261214-030000');
})->with(['new' => 'new', 'killed after the snapshot' => 'exists']);

it('stores the snapshot name before it stops the sandbox', function () {
    $update = endedUpdate($this->dataset);
    $this->sandbox->failures['stop'] = DatasetCommandFailed::for('stop', 1, 'busy');

    ($this->advance)();

    expect($update->fresh()->status)->toBe(DatasetUpdateStatus::Failed)
        ->and($update->fresh()->snapshot_name)->toBeNull();
    Process::assertRan(fn (PendingProcess $process) => str_contains(implode(' ', (array) $process->command), 'snapshot delete tank yak-data-acme-app'));
});

it('ends as unchanged from a stored fingerprint when the container is gone', function () {
    publishedVersion($this->dataset, 'fingerprint-1');
    $update = endedUpdate($this->dataset);
    $this->sandbox->failures['state'] = DatasetCommandFailed::for('read download state', 1, 'Instance not found');

    ($this->advance)();

    expect($update->fresh()->status)->toBe(DatasetUpdateStatus::Unchanged)
        ->and($this->sandbox->calls)->toBe(['remove'])
        ->and($this->dataset->versions()->count())->toBe(1);
});

it('deletes the snapshot an update named when it ends in another way, unless a version has the name', function (bool $hasVersion) {
    $update = endedUpdate($this->dataset, ['snapshot_name' => '20261214-030000']);
    $hasVersion && publishedVersion($this->dataset, 'fingerprint-0', '20261214-030000');
    $this->dataset->update(['enabled_at' => null]);

    ($this->advance)();

    expect($update->fresh()->snapshot_name)->toBeNull()
        ->and($update->fresh()->status)->toBe(DatasetUpdateStatus::Failed);
    $deleted = collect(ranProcessCommands())->contains(fn (string $command): bool => str_contains($command, 'snapshot delete tank yak-data-acme-app 20261214-030000'));
    expect($deleted)->toBe(! $hasVersion);
})->with([false, true]);

it('keeps the snapshot name on the row when the delete fails and tries again after 10 minutes', function () {
    $update = endedUpdate($this->dataset, ['snapshot_name' => '20261214-030000']);
    $this->dataset->update(['enabled_at' => null]);
    Process::fake(fn (PendingProcess $process) => str_contains(implode(' ', (array) $process->command), 'snapshot delete') ? Process::result('', 'busy', 1) : Process::result());

    ($this->advance)();
    expect($update->fresh()->snapshot_name)->toBe('20261214-030000');

    Process::fake();
    ($this->advance)();
    $deletes = fn (): int => count(array_filter(ranProcessCommands(), fn (string $command): bool => str_contains($command, 'snapshot delete')));
    expect($deletes())->toBe(1);

    DatasetUpdate::whereKey($update->id)->update(['updated_at' => now()->subMinutes(11)]);
    ($this->advance)();

    expect($update->fresh()->snapshot_name)->toBeNull()
        ->and($deletes())->toBe(2);
});

it('reads the switch, the approval and the visibility fresh before it stops the sandbox', function (Closure $arrange) {
    $update = endedUpdate($this->dataset);
    $arrange($this);

    ($this->advance)();

    expect($update->fresh()->status)->toBe(DatasetUpdateStatus::Failed)
        ->and($this->sandbox->calls)->toBe(['remove']);
    Process::assertNotRan(fn (PendingProcess $process) => str_contains(implode(' ', (array) $process->command), 'snapshot create'));
})->with([
    'turned off' => [fn ($test) => $test->dataset->update(['enabled_at' => null])],
    'needs a yes' => [fn ($test) => $test->dataset->update(['size_cap_gb' => 100])],
    'public now' => [fn ($test) => $test->repository->update(['github_visibility' => GitHubVisibility::Public])],
]);

it('reads the gate again after the sandbox is made and right before the login reaches it', function (Closure $change, string $sentence) {
    $this->sandbox->afterCreate = fn () => $change($this);

    ($this->advance)();

    $update = $this->dataset->updates()->sole();
    expect($update->status)->toBe(DatasetUpdateStatus::Failed)
        ->and($update->error)->toBe($sentence)
        ->and($update->sandbox_name)->toBeNull()
        ->and($this->sandbox->calls)->toBe(['create', 'remove']);
})->with([
    'disabled' => [fn ($test) => Dataset::whereKey($test->dataset->id)->update(['enabled_at' => null]), 'Updates were turned off.'],
    'approval no longer valid' => [fn ($test) => Dataset::whereKey($test->dataset->id)->update(['size_cap_gb' => 100]), 'The data settings changed and need a new yes.'],
    'became public' => [fn ($test) => $test->repository->update(['github_visibility' => GitHubVisibility::Public]), 'A public repository cannot use a login for its data.'],
]);

it('deletes the container when the dataset row is gone after create', function () {
    $this->sandbox->afterCreate = fn () => Dataset::whereKey($this->dataset->id)->delete();

    ($this->advance)();

    expect($this->sandbox->calls)->toBe(['create', 'remove']);
});

it('keeps an ended row that still names a snapshot when it prunes', function () {
    DatasetUpdate::factory()->count(35)->create(['dataset_id' => $this->dataset->id, 'status' => DatasetUpdateStatus::Failed, 'finished_at' => now()]);
    $kept = $this->dataset->updates()->oldest('id')->first();
    DatasetUpdate::whereKey($kept->id)->update(['snapshot_name' => '20261214-030000', 'updated_at' => now()]);

    ($this->advance)();

    expect($this->dataset->updates()->whereKey($kept->id)->exists())->toBeTrue();
});

it('waits for the next call when too little time is left for the next phase', function (string $movesAt, int $minutes, bool $isSame, bool $hasFingerprint, array $absent) {
    $this->travelTo('2026-12-14 03:00:00');
    publishedVersion($this->dataset, $isSame ? 'fingerprint-1' : 'fingerprint-0');
    $update = activeUpdate($this->dataset);
    $this->sandbox->unit = DatasetUnitState::Succeeded;
    $this->sandbox->onCall = function (string $call) use ($movesAt, $minutes): void {
        if ($call === $movesAt) {
            $this->travelTo(now()->addMinutes($minutes));
        }
    };

    ($this->advance)();

    $update->refresh();
    expect($update->status)->toBe(DatasetUpdateStatus::Running)
        ->and($update->fingerprint !== null)->toBe($hasFingerprint);
    foreach ($absent as $call) {
        expect($this->sandbox->calls)->not->toContain($call);
    }
})->with([
    'no time for the fingerprint' => ['outputTail', 10, false, false, ['fingerprint', 'stop', 'remove']],
    'no time for stop, delete and snapshot' => ['fingerprint', 6, false, true, ['stop', 'remove']],
    'no time to delete an unchanged sandbox' => ['fingerprint', 8, true, true, ['remove']],
]);

it('starts the S3 form without a commit', function () {
    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: acme data\n  mount_path: /data/geo\n  prefix: data/acme\n  version_key: data/acme/CURRENT\n"]);
    config(['yak.datasets.s3' => ['endpoint' => 'https://s.test', 'region' => 'us-east-1', 'bucket' => 'b', 'access_key' => 'k', 'secret' => 's', 'use_path_style_endpoint' => true]]);
    $this->dataset->update(['approved_secret_names' => ['S3 store (data/acme)'], 'size_cap_gb' => null]);

    ($this->advance)();

    expect($this->dataset->updates()->sole()->commit_sha)->toBeNull()
        ->and($this->dataset->updates()->sole()->status)->toBe(DatasetUpdateStatus::Running);
});

it('marks the dataset as one that was fetched with a login before the login starts, and never clears it', function () {
    expect($this->dataset->fresh()->used_login_at)->toBeNull();

    ($this->advance)();

    expect($this->dataset->fresh()->used_login_at)->not->toBeNull();

    $this->dataset->update(['secret_names' => []]);
    expect($this->dataset->fresh()->used_login_at)->not->toBeNull();
});

it('neither downloads nor publishes for a public repository whose volume once held login data', function () {
    $this->dataset->update(['used_login_at' => now(), 'secret_names' => [], 'approved_secret_names' => []]);
    $this->repository->update(['github_visibility' => GitHubVisibility::Public]);
    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: acme data\n  mount_path: /data/geo\n  command: .yak/data.sh\n  size_gb: 900\n"]);

    ($this->advance)();

    expect($this->sandbox->calls)->toBe([])
        ->and($this->dataset->updates()->count())->toBe(0)
        ->and($this->dataset->fresh()->pause_reason)->toBe('This repository is public and its data was downloaded with a login, so sandboxes get none of it. Yak keeps the data; make the repository private to use it again.');
});

it('tells the admins once when a dataset with no version is paused, with the pause sentence as the message', function () {
    Mail::fake();
    User::factory()->create(['is_admin' => true]);
    app(SandboxManager::class)->poolPercent = 84.0;

    ($this->advance)();
    ($this->advance)();

    Mail::assertSent(DatasetProblemMail::class, fn (DatasetProblemMail $mail): bool => str_contains($mail->pause, 'Updates are paused: the server has 84 GB free.'));
    Mail::assertSent(DatasetProblemMail::class, 1);
    expect($this->dataset->fresh()->admins_notified_at)->not->toBeNull();
});

it('tells no admin about a pause while a good version exists', function () {
    Mail::fake();
    User::factory()->create(['is_admin' => true]);
    $version = DatasetVersion::factory()->create(['dataset_id' => $this->dataset->id]);
    $this->dataset->update(['current_version_id' => $version->id, 'checked_at' => now()]);
    app(SandboxManager::class)->poolPercent = 84.0;

    ($this->advance)();

    Mail::assertNothingSent();
});

it('refuses to enable a public repository whose volume came with a login, or whose visibility is unknown', function (?GitHubVisibility $visibility, string $sentence) {
    $this->repository->update(['github_visibility' => $visibility]);
    $this->dataset->update(['secret_names' => [], 'used_login_at' => now(), 'enabled_at' => null]);

    expect(($this->updates)()->enable($this->dataset->fresh(), null, $this->dataset->secret_names ?? [], $this->dataset->declared_size_gb))->toBe($sentence)
        ->and($this->dataset->fresh()->isEnabled())->toBeFalse();
    Queue::assertNothingPushed();
})->with([
    'public' => [GitHubVisibility::Public, 'This repository is public and its data was downloaded with a login, so sandboxes get none of it. Yak keeps the data; make the repository private to use it again.'],
    'unknown' => [null, DatasetUpdates::UNKNOWN_VISIBILITY_LOGIN],
]);

it('refuses to enable when the row changed since the admin looked, and writes no approval', function (array $change) {
    $this->dataset->update(['enabled_at' => null, 'approved_secret_names' => null, 'size_cap_gb' => null, 'secret_names' => ['STORE_PASSWORD'], 'declared_size_gb' => 10]);
    $confirmedNames = ['STORE_PASSWORD'];
    $this->dataset->update($change);

    expect(($this->updates)()->enable($this->dataset->fresh(), null, $confirmedNames, 10))->toBe('The settings changed. Check them again.');

    $dataset = $this->dataset->fresh();
    expect($dataset->isEnabled())->toBeFalse()
        ->and($dataset->approved_secret_names)->toBeNull()
        ->and($dataset->size_cap_gb)->toBeNull();
    Queue::assertNothingPushed();
})->with([
    'other logins' => [['secret_names' => ['STORE_PASSWORD', 'OTHER_TOKEN']]],
    'larger size' => [['declared_size_gb' => 500]],
]);

it('writes exactly the confirmed values when they match', function () {
    $this->dataset->update(['enabled_at' => null, 'approved_secret_names' => null, 'size_cap_gb' => null, 'secret_names' => ['B', 'A'], 'declared_size_gb' => 10]);

    expect(($this->updates)()->enable($this->dataset->fresh(), null, ['A', 'B'], 10))->toBeNull();

    expect($this->dataset->fresh()->approved_secret_names)->toBe(['A', 'B'])->and($this->dataset->fresh()->size_cap_gb)->toBe(10);
});
