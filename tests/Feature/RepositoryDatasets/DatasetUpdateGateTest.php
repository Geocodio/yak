<?php

use App\DataTransferObjects\DatasetUnitState;
use App\Enums\DatasetStatus;
use App\Enums\DatasetUpdateStatus;
use App\Enums\GitHubVisibility;
use App\Exceptions\SandboxCommandFailed;
use App\Jobs\AdvanceDatasetJob;
use App\Mail\DatasetProblemMail;
use App\Models\Repository;
use App\Models\User;
use App\Services\Datasets\DatasetUpdates;
use App\Services\Threads\Contracts\SandboxManager;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/DataUpdateWorld.php';

beforeEach(fn () => dataUpdateWorld());

afterEach(fn () => dataUpdateForgetLogins());

it('copies the data block of the default branch to the row, with the login names', function () {
    $updates = app(DatasetUpdates::class);
    $this->dataset->update(['secret_names' => null]);

    expect($updates->sync($this->repository)->fresh()->only(['name', 'mount_path', 'command', 'declared_size_gb', 'secret_names', 'check_every_hours', 'source_prefix']))
        ->toBe(['name' => 'acme data', 'mount_path' => '/data/geo', 'command' => '.yak/data.sh', 'declared_size_gb' => 900, 'secret_names' => ['STORE_USERNAME', 'STORE_PASSWORD'], 'check_every_hours' => 24, 'source_prefix' => null]);

    dataUpdateStoreConfig();

    expect($updates->sync($this->repository)->fresh()->only(['source_prefix', 'version_key', 'command', 'secret_names']))
        ->toBe(['source_prefix' => 'data/acme', 'version_key' => 'data/acme/CURRENT', 'command' => null, 'secret_names' => ['S3 store (data/acme)']]);

    $other = Repository::factory()->create();
    expect($updates->sync($other)->volume_name)->toStartWith("yak-data-{$other->id}-");

    fakeYakFiles(['config.yml' => "version: 1\n"]);
    expect($updates->sync($this->repository))->toBeNull();
});

it('starts the S3 form without a commit and without a login file on this server', function () {
    dataUpdateStoreConfig();
    config(['yak.datasets.s3' => ['endpoint' => 'https://s.test', 'region' => 'us-east-1', 'bucket' => 'b', 'access_key' => 'k', 'secret' => 's', 'use_path_style_endpoint' => true]]);
    $this->dataset->update(['approved_secret_names' => ['S3 store (data/acme)'], 'size_cap_gb' => null]);

    $update = dataUpdateAdvance()->updates()->sole();

    expect($update->status)->toBe(DatasetUpdateStatus::Running)
        ->and($update->commit_sha)->toBeNull();
});

it('touches neither the sandbox nor Incus for a dataset that is not due', function () {
    $this->dataset->update(['next_check_at' => now()->addSecond()]);

    dataUpdateAdvance();

    expect($this->sandbox->calls)->toBe([]);
    Process::assertNothingRan();
});

it('pauses at the storage watermark, tells the admins once, and clears the pause by itself', function () {
    Mail::fake();
    User::factory()->create(['is_admin' => true]);
    app(SandboxManager::class)->poolPercent = 80.0;

    dataUpdateAdvance();
    $dataset = dataUpdateAdvance();

    expect($this->sandbox->calls)->toBe([])
        ->and($dataset->updates()->count())->toBe(0)
        ->and($dataset->pause_reason)->toBe('Updates are paused: the server has 84 GB free.')
        ->and($dataset->admins_notified_at)->not->toBeNull();
    Mail::assertSent(DatasetProblemMail::class, fn (DatasetProblemMail $mail): bool => $mail->pause === 'Updates are paused: the server has 84 GB free.');
    Mail::assertSentCount(1);

    app(SandboxManager::class)->poolPercent = 79.0;
    $dataset = dataUpdateAdvance();

    expect($dataset->pause_reason)->toBeNull()
        ->and($this->sandbox->calls)->toBe(['create', 'start']);
});

it('tells no admin about a pause while there is data, or when only the storage could not be read', function (bool $hasData, bool $isPoolDown = false) {
    Mail::fake();
    User::factory()->create(['is_admin' => true]);
    if ($hasData) {
        dataUpdatePublished();
        $this->dataset->update(['checked_at' => now()->subDays(30)]);
    } else {
        dataUpdateIncus('storage info');
    }
    app(SandboxManager::class)->poolPercent = 84.0;
    if ($isPoolDown) {
        $this->mock(SandboxManager::class)->shouldReceive('poolUsedPercent')->andThrow(new SandboxCommandFailed('no answer'));
    }

    $dataset = dataUpdateAdvance();

    expect($dataset->pause_reason)->toBe($hasData ? 'Updates are paused: the server has 84 GB free.' : 'Updates are paused: the storage of this server could not be read.');
    Mail::assertNothingSent();
})->with(['has data' => [true], 'free space unreadable' => [false], 'pool unreadable' => [false, true]]);

it('keeps the notice for the first failure when the approval came before the login', function () {
    Mail::fake();
    User::factory()->create(['is_admin' => true]);
    putenv('YAK_DATASET_SECRET_STORE_PASSWORD');

    dataUpdateAdvance();
    Mail::assertNothingSent();

    putenv('YAK_DATASET_SECRET_STORE_PASSWORD=store-pass-9');
    dataUpdateAdvance();
    $this->sandbox->unit = DatasetUnitState::Failed;
    dataUpdateAdvance();
    Mail::assertSentCount(1);
});

it('clears a pause without starting when the dataset is not due', function () {
    $this->dataset->update(['next_check_at' => now()->addHours(3), 'pause_reason' => 'Updates are paused: the server has 84 GB free.']);

    $dataset = dataUpdateAdvance();

    expect($dataset->pause_reason)->toBeNull()
        ->and($this->sandbox->calls)->toBe([]);
});

it('stops a running update at the watermark and tries again after 30 minutes without counting a failure', function () {
    $this->travelTo('2026-12-14 03:00:00');
    dataUpdateAdvance();
    app(SandboxManager::class)->poolPercent = 80.0;
    $this->sandbox->calls = [];

    dataUpdateAdvance();
    $dataset = dataUpdateAdvance();

    expect($this->sandbox->count('remove'))->toBe(1)
        ->and($dataset->updates()->sole()->status)->toBe(DatasetUpdateStatus::Failed)
        ->and($dataset->pause_reason)->toBe('Updates are paused: the server has 84 GB free.')
        ->and($dataset->status)->toBe(DatasetStatus::Absent)
        ->and($dataset->failed_attempts)->toBe(0)
        ->and($dataset->next_check_at?->toDateTimeString())->toBe('2026-12-14 03:30:00');
});

it('stores a sentence and starts nothing when the login cannot be used here', function (Closure $arrange, string $sentence) {
    $arrange($this);

    $dataset = dataUpdateAdvance();

    expect($dataset->pause_reason)->toBe($sentence)
        ->and($this->sandbox->calls)->toBe([])
        ->and($dataset->updates()->count())->toBe(0);
})->with([
    'public repository' => [fn ($test) => $test->repository->update(['github_visibility' => GitHubVisibility::Public]), 'A public repository cannot use a login for its data.'],
    'public repository that once had a login' => [function ($test) {
        $test->repository->update(['github_visibility' => GitHubVisibility::Public]);
        $test->dataset->update(['used_login_at' => now(), 'approved_secret_names' => []]);
        dataUpdateConfig(secrets: '');
    }, 'This repository is public and its data was downloaded with a login, so sandboxes get none of it. Yak keeps the data; make the repository private to use it again.'],
    'login missing on this server' => [fn () => putenv('YAK_DATASET_SECRET_STORE_PASSWORD'), 'This server has no value for STORE_PASSWORD.'],
    'S3 store not set up' => [function ($test) {
        dataUpdateStoreConfig();
        $test->dataset->update(['approved_secret_names' => ['S3 store (data/acme)'], 'size_cap_gb' => null]);
        config(['yak.datasets.s3' => ['endpoint' => '', 'region' => 'us-east-1', 'bucket' => '', 'access_key' => '', 'secret' => '', 'use_path_style_endpoint' => true]]);
    }, 'This server has no value for YAK_DATASETS_S3_ENDPOINT, YAK_DATASETS_S3_BUCKET, YAK_DATASETS_S3_ACCESS_KEY, YAK_DATASETS_S3_SECRET.'],
]);

it('stops an active update and starts nothing when the settings need a new yes or the block is gone', function (Closure $change, string $sentence) {
    $update = dataUpdateRow();
    $change();

    $dataset = dataUpdateAdvance();
    dataUpdateAdvance();

    expect($update->fresh()->status)->toBe(DatasetUpdateStatus::Failed)
        ->and($update->fresh()->error)->toBe($sentence)
        ->and($dataset->failed_attempts)->toBe(0)
        ->and($this->sandbox->calls)->toBe(['remove']);
})->with([
    'a login was added' => [fn () => dataUpdateConfig(secrets: 'STORE_USERNAME, STORE_PASSWORD, EXTRA'), 'The data settings changed and need a new yes.'],
    'the size grew' => [fn () => dataUpdateConfig(sizeGb: 1200), 'The data settings changed and need a new yes.'],
    'the block is gone' => [fn () => fakeYakFiles(['config.yml' => "version: 1\n"]), 'The repository no longer declares this data.'],
    'the repository became public' => [fn () => Repository::query()->update(['github_visibility' => GitHubVisibility::Public]), 'A public repository cannot use a login for its data.'],
]);

it('turns updates off at once, and the next step ends the update and keeps the data', function () {
    $version = dataUpdatePublished();
    $update = dataUpdateRow();
    $this->dataset->update(['pause_reason' => 'old', 'enabled_by_user_id' => User::factory()->create()->id]);

    app(DatasetUpdates::class)->disable($this->dataset);

    expect($this->dataset->fresh()->only(['enabled_at', 'enabled_by_user_id', 'approved_secret_names', 'pause_reason']))
        ->toBe(['enabled_at' => null, 'enabled_by_user_id' => null, 'approved_secret_names' => null, 'pause_reason' => null])
        ->and($this->sandbox->calls)->toBe([])
        ->and($update->fresh()->status)->toBe(DatasetUpdateStatus::Running);
    Queue::assertPushed(AdvanceDatasetJob::class, 1);

    $dataset = dataUpdateAdvance();

    expect($this->sandbox->calls)->toBe(['remove'])
        ->and($update->fresh()->error)->toBe('Updates were turned off.')
        ->and($dataset->current_version_id)->toBe($version->id);
});

it('enables with exactly the confirmed logins and size, in any order, and makes the dataset due', function () {
    $user = User::factory()->create();
    $this->dataset->update(['enabled_at' => null, 'approved_secret_names' => null, 'size_cap_gb' => null, 'secret_names' => ['B', 'A', 'C'], 'declared_size_gb' => 10, 'next_check_at' => now()->addDay(), 'failed_attempts' => 2, 'pause_reason' => 'old']);

    expect(app(DatasetUpdates::class)->enable($this->dataset->fresh(), $user, ['C', 'A', 'B'], 10))->toBeNull();

    $dataset = $this->dataset->fresh();
    expect($dataset->enabled_at?->toDateTimeString())->toBe(now()->toDateTimeString())
        ->and($dataset->enabled_by_user_id)->toBe($user->id)
        ->and($dataset->approved_secret_names)->toBe(['C', 'A', 'B'])
        ->and($dataset->size_cap_gb)->toBe(10)
        ->and($dataset->next_check_at?->toDateTimeString())->toBe(now()->toDateTimeString())
        ->and($dataset->failed_attempts)->toBe(0)
        ->and($dataset->pause_reason)->toBeNull();
    Queue::assertPushed(AdvanceDatasetJob::class, fn (AdvanceDatasetJob $job): bool => $job->datasetId === $dataset->id);
});

it('refuses to enable and writes nothing', function (array $change, ?GitHubVisibility $visibility, string $sentence) {
    $this->repository->update(['github_visibility' => $visibility]);
    $this->dataset->update(['enabled_at' => null, 'approved_secret_names' => null, 'size_cap_gb' => null, 'secret_names' => [], 'declared_size_gb' => 10, 'used_login_at' => now()]);
    $this->dataset->update($change);

    expect(app(DatasetUpdates::class)->enable($this->dataset->fresh(), null, [], 10))->toBe($sentence);

    $dataset = $this->dataset->fresh();
    expect($dataset->enabled_at)->toBeNull()
        ->and($dataset->approved_secret_names)->toBeNull()
        ->and($dataset->size_cap_gb)->toBeNull();
    Queue::assertNothingPushed();
})->with([
    'other logins than confirmed' => [['secret_names' => ['OTHER_TOKEN']], GitHubVisibility::Private, 'The settings changed. Check them again.'],
    'other size than confirmed' => [['declared_size_gb' => 500], GitHubVisibility::Private, 'The settings changed. Check them again.'],
    'public, data came with a login' => [[], GitHubVisibility::Public, 'This repository is public and its data was downloaded with a login, so sandboxes get none of it. Yak keeps the data; make the repository private to use it again.'],
    'visibility unknown' => [[], null, 'Yak does not know yet whether this repository is public, so it cannot use data downloaded with a login. Try again after the next repository sync.'],
]);

it('retries now without losing the failure count', function () {
    $this->dataset->update(['next_check_at' => now()->addHours(5), 'failed_attempts' => 2]);

    app(DatasetUpdates::class)->retryNow($this->dataset);

    expect($this->dataset->fresh()->next_check_at?->toDateTimeString())->toBe(now()->toDateTimeString())
        ->and($this->dataset->fresh()->failed_attempts)->toBe(2);
    Queue::assertPushed(AdvanceDatasetJob::class, fn (AdvanceDatasetJob $job): bool => $job->datasetId === $this->dataset->id);
});
