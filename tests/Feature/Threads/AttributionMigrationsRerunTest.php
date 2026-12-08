<?php

use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadParticipant;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Support\Backfills\BackfillThreadParticipants;
use App\Support\Backfills\BackfillThreadTurnMessageAuthors;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function runMigrationUp(string $file): void
{
    (require database_path('migrations/' . $file))->up();
}

it('runs the participants backfill twice and keeps the same rows and positions', function () {
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    [$first, $second, $third] = User::factory()->count(3)->create();

    foreach ([[$second, 1], [$first, 2], [$third, 3]] as [$driver, $day]) {
        TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'driver_user_id' => $driver->id, 'started_at' => now()->subDays(10 - $day)]);
    }

    (new BackfillThreadParticipants)->run();
    $afterFirstRun = ThreadParticipant::query()->orderBy('position')->get(['thread_id', 'user_id', 'position', 'first_acted_at'])->toArray();
    $sharedAt = $thread->refresh()->shared_work_started_at;

    // A rerun after a partial earlier pass: one row is missing and must come back at its own position.
    ThreadParticipant::query()->where('user_id', $first->id)->delete();
    (new BackfillThreadParticipants)->run();

    expect(ThreadParticipant::query()->orderBy('position')->get(['thread_id', 'user_id', 'position', 'first_acted_at'])->toArray())->toBe($afterFirstRun)
        ->and(array_column($afterFirstRun, 'user_id'))->toBe([$second->id, $first->id, $third->id])
        ->and($thread->refresh()->shared_work_started_at?->equalTo($sharedAt))->toBeTrue();
});

it('runs the message author backfill twice and keeps the same rows', function () {
    $driver = User::factory()->create();
    $task = YakTask::factory()->create();
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $task->thread_id, 'driver_user_id' => $driver->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => 'prompt', 'text' => 'Please fix it', 'author_user_id' => null]);

    (new BackfillThreadTurnMessageAuthors)->run();
    $afterFirstRun = ThreadTurnMessage::query()->orderBy('id')->get(['id', 'author_user_id'])->toArray();
    (new BackfillThreadTurnMessageAuthors)->run();

    expect(ThreadTurnMessage::query()->orderBy('id')->get(['id', 'author_user_id'])->toArray())->toBe($afterFirstRun)
        ->and($afterFirstRun[0]['author_user_id'])->toBe($driver->id);
});

it('runs each attribution migration again after its schema step already ran', function () {
    runMigrationUp('2026_12_21_000003_create_thread_participants_table.php');
    runMigrationUp('2026_12_21_000004_add_shared_work_started_at_to_threads_table.php');
    runMigrationUp('2026_12_21_000005_add_author_user_id_to_thread_turn_messages_table.php');

    expect(Schema::hasTable('thread_participants'))->toBeTrue()
        ->and(Schema::hasColumn('threads', 'shared_work_started_at'))->toBeTrue()
        ->and(Schema::hasColumn('thread_turn_messages', 'author_user_id'))->toBeTrue()
        ->and(DB::table('thread_participants')->count())->toBe(0);
});

it('creates the missing indexes and foreign keys when an earlier participants migration died after creating the table', function () {
    Schema::drop('thread_participants');
    Schema::create('thread_participants', function (Blueprint $table) {
        $table->id();
        $table->foreignId('thread_id');
        $table->foreignId('user_id');
        $table->unsignedSmallInteger('position');
        $table->timestamp('first_acted_at');
        $table->timestamps();
    });

    runMigrationUp('2026_12_21_000003_create_thread_participants_table.php');

    $uniqueIndexes = collect(Schema::getIndexes('thread_participants'))->where('unique', true)->pluck('columns')->all();
    $foreignKeys = collect(Schema::getForeignKeys('thread_participants'))->mapWithKeys(fn (array $key): array => [$key['columns'][0] => $key['foreign_table']])->all();

    expect($uniqueIndexes)->toContain(['thread_id', 'user_id'])->toContain(['thread_id', 'position'])
        ->and($foreignKeys)->toMatchArray(['thread_id' => 'threads', 'user_id' => 'users']);
});

it('adds the missing foreign key when the author column exists without it', function () {
    Schema::table('thread_turn_messages', function (Blueprint $table) {
        $table->dropConstrainedForeignId('author_user_id');
    });
    Schema::table('thread_turn_messages', function (Blueprint $table) {
        $table->foreignId('author_user_id')->nullable()->after('author_name');
    });

    runMigrationUp('2026_12_21_000005_add_author_user_id_to_thread_turn_messages_table.php');

    expect(collect(Schema::getForeignKeys('thread_turn_messages'))->contains(fn (array $key): bool => $key['columns'] === ['author_user_id'] && $key['foreign_table'] === 'users'))->toBeTrue();
});

it('runs the stopped-by and run-id migrations again without a duplicate column', function () {
    runMigrationUp('2026_12_21_000006_add_stopped_by_user_id_to_task_runs_table.php');
    runMigrationUp('2026_12_21_000007_add_task_run_id_to_artifact_versions_table.php');

    expect(Schema::hasColumn('task_runs', 'stopped_by_user_id'))->toBeTrue()
        ->and(Schema::hasColumn('artifacts', 'task_run_id'))->toBeTrue()
        ->and(Schema::hasColumn('artifact_versions', 'task_run_id'))->toBeTrue();
});

it('adds the missing foreign keys when the stopped-by and run-id columns exist without them', function () {
    foreach ([['task_runs', 'stopped_by_user_id'], ['artifacts', 'task_run_id'], ['artifact_versions', 'task_run_id']] as [$tableName, $column]) {
        Schema::table($tableName, function (Blueprint $table) use ($column) {
            $table->dropConstrainedForeignId($column);
        });
        Schema::table($tableName, function (Blueprint $table) use ($column) {
            $table->foreignId($column)->nullable();
        });
    }

    runMigrationUp('2026_12_21_000006_add_stopped_by_user_id_to_task_runs_table.php');
    runMigrationUp('2026_12_21_000007_add_task_run_id_to_artifact_versions_table.php');

    foreach ([['task_runs', 'stopped_by_user_id', 'users'], ['artifacts', 'task_run_id', 'task_runs'], ['artifact_versions', 'task_run_id', 'task_runs']] as [$tableName, $column, $foreignTable]) {
        expect(collect(Schema::getForeignKeys($tableName))->contains(fn (array $key): bool => $key['columns'] === [$column] && $key['foreign_table'] === $foreignTable))->toBeTrue("{$tableName}.{$column}");
    }
});

it('runs the drained send keys foreign key migration again after it already ran and restores the cascade on the way down', function () {
    $migration = require database_path('migrations/2026_12_21_000007_set_drained_send_keys_author_null_on_user_delete.php');
    $deleteRule = fn (): ?string => collect(Schema::getForeignKeys('drained_send_keys'))->firstWhere('columns', ['author_user_id'])['on_delete'] ?? null;

    $migration->up();
    $migration->up();
    expect($deleteRule())->toBe('set null');

    $migration->down();
    $migration->down();
    expect($deleteRule())->toBe('cascade');

    Schema::table('drained_send_keys', fn (Blueprint $table) => $table->dropForeign(['author_user_id']));
    $migration->up();

    expect($deleteRule())->toBe('set null');
});
