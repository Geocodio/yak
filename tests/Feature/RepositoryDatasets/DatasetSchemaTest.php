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
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

function dataSetupMigration(): object
{
    return require database_path('migrations/2026_12_31_000027_add_updates_and_approvals_to_datasets.php');
}

it('relates a dataset to its repository, versions, clones and updates', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    $dataset = Dataset::factory()->command()->enabled()->running()->create(['enabled_by_user_id' => $user->id, 'last_fetched_at' => now()]);
    DatasetUpdate::factory()->for($dataset)->create(['status' => DatasetUpdateStatus::Failed]);
    $version = DatasetVersion::factory()->for($dataset)->create(['version' => 'v1']);
    $thread = Thread::factory()->create();
    $clone = DatasetClone::factory()->for($version, 'version')->for($thread, 'owner')->create();

    expect($dataset->fresh()->status)->toBe(DatasetStatus::Absent)
        ->and($dataset->fresh()->last_fetched_at)->toBeInstanceOf(CarbonImmutable::class)
        ->and($dataset->isEnabled())->toBeTrue()
        ->and($dataset->activeUpdate()->status)->toBe(DatasetUpdateStatus::Running)
        ->and($dataset->repository->dataset->is($dataset))->toBeTrue()
        ->and($clone->owner->is($thread))->toBeTrue()
        ->and($version->liveClones)->toHaveCount(1)
        ->and(fn () => DatasetVersion::factory()->for($dataset)->create(['version' => 'v1']))->toThrow(UniqueConstraintViolationException::class);

    $clone->update(['destroyed_at' => now()]);
    expect($version->refresh()->liveClones)->toHaveCount(0)
        ->and($version->clones)->toHaveCount(1);

    $user->delete();
    expect($dataset->refresh()->enabled_by_user_id)->toBeNull();

    $dataset->repository->delete();
    expect(DatasetUpdate::count())->toBe(0);
});

it('withholds data fetched with a login from a repository that is public, unknown or gone', function (): void {
    $repository = Repository::factory()->create();
    $dataset = Dataset::factory()->command()->create(['repository_id' => $repository->id]);
    $isWithheld = function (?string $visibility, array $attributes = []) use ($repository, $dataset): bool {
        DB::table('repositories')->where('id', $repository->id)->update(['github_visibility' => $visibility]);

        return $dataset->fill($attributes)->isWithheld();
    };

    expect($isWithheld('private'))->toBeFalse()
        ->and($isWithheld('public'))->toBeTrue()
        ->and($isWithheld(null))->toBeTrue()
        ->and($isWithheld('public', ['secret_names' => []]))->toBeFalse()
        ->and($isWithheld('public', ['used_login_at' => now()]))->toBeTrue()
        ->and($dataset->hasHadLogin([]))->toBeTrue();

    $dataset->repository_id = 999999;
    expect($dataset->isWithheld())->toBeTrue();
});

it('approves the rows that existed before approvals, once, and leaves declared rows alone', function (): void {
    $migration = dataSetupMigration();
    $migration->down();

    DB::table('datasets')->insert([
        'repository_id' => Repository::factory()->create()->id, 'name' => 'acme', 'source_prefix' => 'data/acme', 'version_key' => 'data/acme/CURRENT',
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

it('finishes a migration that stopped half way', function (): void {
    $dataset = Dataset::factory()->create(['source_prefix' => 'data/acme']);
    $declared = Dataset::factory()->command()->create();
    DB::table('datasets')->where('id', $dataset->id)->update(['enabled_at' => null, 'secret_names' => null, 'approved_secret_names' => null, 'created_at' => null]);
    Schema::table('datasets', fn ($table) => $table->dropColumn('pause_reason'));
    Schema::table('dataset_updates', fn ($table) => $table->dropColumn(['fingerprint', 'snapshot_name']));

    dataSetupMigration()->up();

    expect(Schema::hasColumn('datasets', 'pause_reason'))->toBeTrue()
        ->and(Schema::hasColumns('dataset_updates', ['fingerprint', 'snapshot_name']))->toBeTrue()
        ->and($dataset->refresh()->approved_secret_names)->toBe(['S3 store (data/acme)'])
        ->and($dataset->enabled_at)->not->toBeNull()
        ->and(DB::table('datasets')->where('id', $dataset->id)->value('secret_names'))->toBe('["S3 store (data/acme)"]')
        ->and($declared->refresh()->enabled_at)->toBeNull();
});

it('marks only the rows that were fetched with a login, also after a half run', function (): void {
    $migration = dataSetupMigration();
    $migration->down();
    $migration->down();
    expect(Schema::hasTable('dataset_updates'))->toBeFalse();

    $row = fn (string $volume, array $attributes): int => DB::table('datasets')->insertGetId($attributes + [
        'repository_id' => Repository::factory()->create()->id, 'name' => 'acme', 'mount_path' => '/data/geo',
        'volume_name' => $volume, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $s3 = $row('one', ['source_prefix' => 'data/acme', 'version_key' => 'data/acme/CURRENT']);
    $withNames = $row('two', ['source_prefix' => '', 'version_key' => '']);
    $withoutLogin = $row('three', ['source_prefix' => '', 'version_key' => '']);

    // A run that died right after it added the column.
    Schema::table('datasets', fn ($table) => $table->timestamp('used_login_at')->nullable());
    Schema::table('datasets', fn ($table) => $table->json('secret_names')->nullable());
    DB::table('datasets')->where('id', $withNames)->update(['secret_names' => json_encode(['DATA_TOKEN'])]);
    DB::table('datasets')->where('id', $withoutLogin)->update(['secret_names' => json_encode([])]);

    $migration->up();
    $migration->up();

    $mark = fn (int $id): mixed => DB::table('datasets')->where('id', $id)->value('used_login_at');
    expect($mark($s3))->not->toBeNull()
        ->and($mark($withNames))->not->toBeNull()
        ->and($mark($withoutLogin))->toBeNull()
        ->and(Schema::hasColumns('dataset_clones', ['settled_at', 'mount_path']))->toBeTrue()
        ->and(Schema::hasColumns('dataset_updates', ['fingerprint', 'snapshot_name']))->toBeTrue();
});

it('settles every live copy again at its next start, and leaves removed copies alone', function (): void {
    $live = DatasetClone::factory()->create(['settled_at' => now()]);
    $removed = DatasetClone::factory()->create(['settled_at' => now(), 'destroyed_at' => now()]);

    (require database_path('migrations/2027_02_01_000004_settle_live_dataset_clones_again.php'))->up();

    expect($live->refresh()->settled_at)->toBeNull()
        ->and($removed->refresh()->settled_at)->not->toBeNull();
});
