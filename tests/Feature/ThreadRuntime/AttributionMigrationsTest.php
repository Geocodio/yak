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

function threadRuntimeMigrate(string ...$migrations): void
{
    foreach ($migrations as $migration) {
        (require database_path("migrations/2026_12_21_{$migration}.php"))->up();
    }
}

it('runs the attribution backfills twice and keeps the same rows and positions', function (): void {
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    [$first, $second, $third] = User::factory()->count(3)->create();
    foreach ([[$second, 1], [$first, 2], [$third, 3]] as [$driver, $day]) {
        $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'driver_user_id' => $driver->id, 'started_at' => now()->subDays(10 - $day)]);
    }
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => 'prompt', 'text' => 'Please fix it', 'author_user_id' => null]);
    $participants = fn (): array => ThreadParticipant::query()->orderBy('position')->get(['thread_id', 'user_id', 'position', 'first_acted_at'])->toArray();
    $authors = fn (): array => ThreadTurnMessage::query()->orderBy('id')->get(['id', 'author_user_id'])->toArray();

    (new BackfillThreadParticipants)->run();
    (new BackfillThreadTurnMessageAuthors)->run();
    [$participantsAfterFirstRun, $authorsAfterFirstRun] = [$participants(), $authors()];
    $sharedAt = $thread->refresh()->shared_work_started_at;

    // A rerun after a partial earlier pass: one row is missing and must come back at its own position.
    ThreadParticipant::query()->where('user_id', $first->id)->delete();
    $this->travel(1)->hours();
    (new BackfillThreadParticipants)->run();
    (new BackfillThreadTurnMessageAuthors)->run();

    expect($participants())->toBe($participantsAfterFirstRun)
        ->and(array_column($participantsAfterFirstRun, 'user_id'))->toBe([$second->id, $first->id, $third->id])
        ->and($sharedAt)->not->toBeNull()
        ->and($thread->refresh()->shared_work_started_at?->equalTo($sharedAt))->toBeTrue()
        ->and($authors())->toBe($authorsAfterFirstRun)
        ->and($authorsAfterFirstRun[0]['author_user_id'])->toBe($third->id);
});

it('runs each attribution migration again and adds what an earlier run did not finish', function (): void {
    threadRuntimeMigrate('000003_create_thread_participants_table', '000004_add_shared_work_started_at_to_threads_table', '000005_add_author_user_id_to_thread_turn_messages_table', '000006_add_stopped_by_user_id_to_task_runs_table', '000007_add_task_run_id_to_artifact_versions_table');

    expect(Schema::hasTable('thread_participants'))->toBeTrue()
        ->and(Schema::hasColumn('threads', 'shared_work_started_at'))->toBeTrue()
        ->and(Schema::hasColumn('thread_turn_messages', 'author_user_id'))->toBeTrue()
        ->and(Schema::hasColumn('task_runs', 'stopped_by_user_id'))->toBeTrue()
        ->and(Schema::hasColumn('artifacts', 'task_run_id'))->toBeTrue()
        ->and(Schema::hasColumn('artifact_versions', 'task_run_id'))->toBeTrue()
        ->and(DB::table('thread_participants')->count())->toBe(0);

    // The participants migration died after creating the table, and the columns exist without their foreign keys.
    Schema::drop('thread_participants');
    Schema::create('thread_participants', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('thread_id');
        $table->foreignId('user_id');
        $table->unsignedSmallInteger('position');
        $table->timestamp('first_acted_at');
        $table->timestamps();
    });
    $columns = [['thread_turn_messages', 'author_user_id', 'users'], ['task_runs', 'stopped_by_user_id', 'users'], ['artifacts', 'task_run_id', 'task_runs'], ['artifact_versions', 'task_run_id', 'task_runs']];
    foreach ($columns as [$tableName, $column]) {
        Schema::table($tableName, fn (Blueprint $table) => $table->dropConstrainedForeignId($column));
        Schema::table($tableName, function (Blueprint $table) use ($column): void {
            $table->foreignId($column)->nullable();
        });
    }

    threadRuntimeMigrate('000003_create_thread_participants_table', '000005_add_author_user_id_to_thread_turn_messages_table', '000006_add_stopped_by_user_id_to_task_runs_table', '000007_add_task_run_id_to_artifact_versions_table');

    $uniqueIndexes = collect(Schema::getIndexes('thread_participants'))->where('unique', true)->pluck('columns')->all();
    expect($uniqueIndexes)->toContain(['thread_id', 'user_id'])->toContain(['thread_id', 'position']);

    foreach ([['thread_participants', 'thread_id', 'threads'], ['thread_participants', 'user_id', 'users'], ...$columns] as [$tableName, $column, $foreignTable]) {
        $hasKey = collect(Schema::getForeignKeys($tableName))->contains(fn (array $key): bool => $key['columns'] === [$column] && $key['foreign_table'] === $foreignTable);
        expect($hasKey)->toBeTrue("{$tableName}.{$column}");
    }
});

it('runs the drained send keys foreign key migration again in both directions', function (): void {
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
