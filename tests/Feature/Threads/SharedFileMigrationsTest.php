<?php

use App\Models\Thread;
use App\Models\YakTask;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const KEPT_FROM_VERSION_MIGRATION = '2026_12_27_000001_add_kept_from_version_to_artifacts_table.php';

function keptFromVersionMigration(): object
{
    return require database_path('migrations/' . KEPT_FROM_VERSION_MIGRATION);
}

it('adds the column that says where the kept versions start', function () {
    expect(Schema::hasColumn('artifacts', 'kept_from_version'))->toBeTrue();
});

it('runs again after the column exists', function () {
    keptFromVersionMigration()->up();
    keptFromVersionMigration()->up();

    expect(Schema::hasColumn('artifacts', 'kept_from_version'))->toBeTrue();
});

it('rolls back and forward', function () {
    $migration = keptFromVersionMigration();

    $migration->down();
    expect(Schema::hasColumn('artifacts', 'kept_from_version'))->toBeFalse();

    $migration->down();
    $migration->up();
    expect(Schema::hasColumn('artifacts', 'kept_from_version'))->toBeTrue();
});

it('keeps the rows that exist when the column is added', function () {
    Schema::table('artifacts', fn (Blueprint $table) => $table->dropColumn('kept_from_version'));
    $id = DB::table('artifacts')->insertGetId(['yak_task_id' => YakTask::factory()->create()->id, 'type' => 'file', 'filename' => 'a.csv', 'disk_path' => 'x/a.csv', 'role' => 'shared']);

    keptFromVersionMigration()->up();

    expect(DB::table('artifacts')->where('id', $id)->value('kept_from_version'))->toBeNull();
});

it('the redeliver migration clears the delivery time on open threads only', function () {
    $open = Thread::factory()->create(['standing_instructions_delivered_at' => now()->subDay()]);
    $closed = Thread::factory()->closed()->create(['standing_instructions_delivered_at' => now()->subDay()]);

    (require database_path('migrations/2026_12_27_000002_redeliver_shared_file_rule_to_open_threads.php'))->up();

    expect($open->refresh()->standing_instructions_delivered_at)->toBeNull()
        ->and($closed->refresh()->standing_instructions_delivered_at)->not->toBeNull();
});
