<?php

use App\Models\Artifact;
use App\Models\Thread;
use App\Models\YakTask;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('adds the column for the first kept version, leaves it empty on existing rows and can run again or roll back', function () {
    $migration = require database_path('migrations/2026_12_27_000001_add_kept_from_version_to_artifacts_table.php');

    $migration->down();
    $migration->down();
    expect(Schema::hasColumn('artifacts', 'kept_from_version'))->toBeFalse();

    $task = YakTask::factory()->create();
    $id = DB::table('artifacts')->insertGetId(['yak_task_id' => $task->id, 'type' => 'file', 'filename' => 'a.csv', 'disk_path' => 'x/a.csv', 'role' => 'shared']);

    $migration->up();
    $migration->up();

    expect(Schema::hasColumn('artifacts', 'kept_from_version'))->toBeTrue()
        ->and(DB::table('artifacts')->where('id', $id)->value('kept_from_version'))->toBeNull();

    // A schema change ends the test transaction on MariaDB, so the rows are removed by hand.
    Artifact::query()->whereKey($id)->delete();
    $task->delete();
});

it('clears the delivery time of the standing instructions on open threads only', function () {
    $open = Thread::factory()->create(['standing_instructions_delivered_at' => now()->subDay()]);
    $closed = Thread::factory()->closed()->create(['standing_instructions_delivered_at' => now()->subDay()]);

    (require database_path('migrations/2026_12_27_000002_redeliver_shared_file_rule_to_open_threads.php'))->up();

    expect($open->refresh()->standing_instructions_delivered_at)->toBeNull()
        ->and($closed->refresh()->standing_instructions_delivered_at)->not->toBeNull();
});
