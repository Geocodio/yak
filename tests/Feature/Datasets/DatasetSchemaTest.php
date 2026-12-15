<?php

use App\Enums\DatasetStatus;
use App\Enums\DatasetUpdateStatus;
use App\Models\Dataset;
use App\Models\DatasetClone;
use App\Models\DatasetUpdate;
use App\Models\DatasetVersion;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Datasets\DatasetConfig;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

it('creates a dataset with versions and clones through factories', function () {
    $dataset = Dataset::factory()->for(Repository::factory())->create();
    expect($dataset->status)->toBe(DatasetStatus::Absent);

    $version = DatasetVersion::factory()->for($dataset)->create(['version' => 'v1']);
    expect(fn () => DatasetVersion::factory()->for($dataset)->create(['version' => 'v1']))
        ->toThrow(UniqueConstraintViolationException::class);

    $thread = Thread::factory()->create();
    $clone = DatasetClone::factory()->for($version, 'version')->for($thread, 'owner')->create();

    expect($clone->owner->is($thread))->toBeTrue()
        ->and($version->liveClones)->toHaveCount(1)
        ->and($dataset->repository->dataset->is($dataset))->toBeTrue();

    $clone->update(['destroyed_at' => now()]);
    expect($version->refresh()->liveClones)->toHaveCount(0)
        ->and($version->clones)->toHaveCount(1);
});

it('exposes the s3 config keys with a path style default of true', function () {
    expect(config('yak.datasets.s3.use_path_style_endpoint'))->toBeTrue()
        ->and(array_keys(config('yak.datasets.s3')))->toBe(['endpoint', 'region', 'bucket', 'access_key', 'secret', 'use_path_style_endpoint']);
});

function datasetConfig(array $overrides = []): DatasetConfig
{
    return DatasetConfig::fromArray($overrides + [
        'name' => 'acme', 'mount_path' => '/data/geo', 'command' => 'make download',
        'version_file' => 'VERSION', 'secrets' => ['DATA_TOKEN', 'OTHER'], 'size_gb' => 10,
    ]);
}

it('applies the migration twice without enabling an unapproved dataset', function () {
    $migration = require database_path('migrations/2026_12_31_000027_add_updates_and_approvals_to_datasets.php');
    $migration->down();

    $repositoryId = Repository::factory()->create()->id;
    DB::table('datasets')->insert([
        'repository_id' => $repositoryId, 'name' => 'acme', 'source_prefix' => 'data/acme', 'version_key' => 'data/acme/CURRENT',
        'mount_path' => '/data/geo', 'declared_size_gb' => 7, 'volume_name' => 'yak-data-acme', 'created_at' => '2026-01-02 03:04:05', 'updated_at' => now(),
    ]);

    $migration->up();
    $dataset = Dataset::firstOrFail();
    expect($dataset->enabled_at->toDateTimeString())->toBe('2026-01-02 03:04:05')
        ->and($dataset->approved_secret_names)->toBe(['S3 store (data/acme)'])
        ->and($dataset->secret_names)->toBe(['S3 store (data/acme)'])
        ->and($dataset->size_cap_gb)->toBe(7)
        ->and($dataset->check_every_hours)->toBe(24);

    $dataset->update(['enabled_at' => null, 'size_cap_gb' => null]);
    $migration->up();
    expect($dataset->refresh()->enabled_at)->toBeNull()->and($dataset->size_cap_gb)->toBeNull();
});

it('finishes a migration that stopped half way and leaves declared rows alone', function () {
    $migration = require database_path('migrations/2026_12_31_000027_add_updates_and_approvals_to_datasets.php');
    $dataset = Dataset::factory()->create(['source_prefix' => 'data/acme']);
    $declared = Dataset::factory()->command()->create();
    DB::table('datasets')->where('id', $dataset->id)->update(['enabled_at' => null, 'secret_names' => null, 'approved_secret_names' => null, 'created_at' => null]);
    Schema::table('datasets', fn ($table) => $table->dropColumn('pause_reason'));

    $migration->up();

    expect(Schema::hasColumn('datasets', 'pause_reason'))->toBeTrue()
        ->and($dataset->refresh()->approved_secret_names)->toBe(['S3 store (data/acme)'])
        ->and($dataset->enabled_at)->not->toBeNull()
        ->and(DB::table('datasets')->where('id', $dataset->id)->value('secret_names'))->toBe('["S3 store (data/acme)"]')
        ->and($declared->refresh()->enabled_at)->toBeNull();
});

it('adds the stored progress columns to an update table that exists without them', function () {
    $migration = require database_path('migrations/2026_12_31_000027_add_updates_and_approvals_to_datasets.php');
    Schema::table('dataset_updates', fn ($table) => $table->dropColumn(['fingerprint', 'snapshot_name']));

    $migration->up();
    $migration->up();

    expect(Schema::hasColumns('dataset_updates', ['fingerprint', 'snapshot_name']))->toBeTrue();
    $migration->down();
    expect(Schema::hasTable('dataset_updates'))->toBeFalse();
    $migration->up();
    expect(Schema::hasColumns('dataset_updates', ['fingerprint', 'snapshot_name']))->toBeTrue();
});

it('needs approval until enabled', function () {
    $dataset = Dataset::factory()->command()->create();
    expect($dataset->needsApproval(datasetConfig()))->toBeTrue();
});

it('needs approval for each reason only', function () {
    expect(Dataset::factory()->enabled()->command()->create()->approved_secret_names)->toBe(['DATA_TOKEN'])
        ->and(Dataset::factory()->command()->enabled()->create()->approved_secret_names)->toBe(['DATA_TOKEN']);

    $dataset = Dataset::factory()->command()->enabled()->create([
        'approved_secret_names' => ['OTHER', 'DATA_TOKEN'], 'size_cap_gb' => 10,
    ]);

    expect($dataset->needsApproval(datasetConfig()))->toBeFalse()
        ->and($dataset->needsApproval(datasetConfig(['size_gb' => 3, 'command' => 'other command'])))->toBeFalse()
        ->and($dataset->needsApproval(datasetConfig(['secrets' => ['DATA_TOKEN', 'OTHER', 'NEW']])))->toBeTrue()
        ->and($dataset->needsApproval(datasetConfig(['secrets' => ['DATA_TOKEN']])))->toBeTrue()
        ->and($dataset->needsApproval(datasetConfig(['size_gb' => 11])))->toBeTrue()
        ->and($dataset->needsApproval(datasetConfig(['size_gb' => null])))->toBeTrue()
        ->and($dataset->needsApproval(datasetConfig(['command' => null, 'prefix' => 'data/acme', 'version_key' => 'k'])))->toBeTrue();

    $dataset->update(['size_cap_gb' => null]);
    expect($dataset->needsApproval(datasetConfig(['size_gb' => 999])))->toBeFalse()
        ->and($dataset->needsApproval(datasetConfig(['size_gb' => null])))->toBeFalse();
});

it('finds the active update and deletes updates with the repository', function () {
    Queue::fake();
    $dataset = Dataset::factory()->command()->enabled()->running()->create();
    DatasetUpdate::factory()->for($dataset)->create(['status' => DatasetUpdateStatus::Failed]);

    expect($dataset->activeUpdate()->status)->toBe(DatasetUpdateStatus::Running)
        ->and(DatasetUpdateStatus::Starting->isActive())->toBeTrue()
        ->and(DatasetUpdateStatus::Changed->isActive())->toBeFalse()
        ->and($dataset->isEnabled())->toBeTrue();

    $dataset->repository->delete();
    expect(DatasetUpdate::count())->toBe(0);
});

it('clears the enabling user when that user is deleted', function () {
    $user = User::factory()->create();
    $dataset = Dataset::factory()->command()->enabled()->create(['enabled_by_user_id' => $user->id]);
    $user->delete();
    expect($dataset->refresh()->enabled_by_user_id)->toBeNull();
});

it('adds the sticky login mark and the settle columns, marks only rows fetched with a login, and finishes after a half run', function () {
    $migration = require database_path('migrations/2026_12_31_000027_add_updates_and_approvals_to_datasets.php');
    $migration->down();
    $migration->down();
    $row = fn (array $attributes) => DB::table('datasets')->insertGetId($attributes + [
        'repository_id' => Repository::factory()->create()->id, 'name' => 'acme', 'mount_path' => '/data/geo',
        'volume_name' => 'yak-data-' . uniqid(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $s3 = $row(['source_prefix' => 'data/acme', 'version_key' => 'data/acme/CURRENT']);
    $withNames = $row(['source_prefix' => '', 'version_key' => '']);
    $withoutLogin = $row(['source_prefix' => '', 'version_key' => '']);

    // A run that died right after it added the column.
    Schema::table('datasets', fn ($table) => $table->timestamp('used_login_at')->nullable());
    Schema::table('datasets', fn ($table) => $table->json('secret_names')->nullable());
    DB::table('datasets')->where('id', $withNames)->update(['secret_names' => json_encode(['DATA_TOKEN'])]);
    DB::table('datasets')->where('id', $withoutLogin)->update(['secret_names' => json_encode([])]);

    $migration->up();
    $migration->up();

    expect(DB::table('datasets')->where('id', $s3)->value('used_login_at'))->not->toBeNull()
        ->and(DB::table('datasets')->where('id', $withNames)->value('used_login_at'))->not->toBeNull()
        ->and(DB::table('datasets')->where('id', $withoutLogin)->value('used_login_at'))->toBeNull()
        ->and(Schema::hasColumns('dataset_clones', ['settled_at', 'mount_path']))->toBeTrue();
});
