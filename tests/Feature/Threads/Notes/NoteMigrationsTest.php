<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

it('rolls the note migrations back, creates everything again, and repairs a half run on a rerun', function () {
    $migrations = array_map(fn (string $file): object => require database_path("migrations/{$file}.php"), [
        '2026_12_26_000001_create_thread_notes_table',
        '2026_12_26_000002_add_note_set_to_message_tables',
        '2026_12_26_000003_add_last_note_number_to_threads_table',
    ]);
    $columns = [['threads', 'last_note_number'], ['pending_steering_messages', 'note_set'], ['thread_turn_messages', 'note_set']];
    $up = fn () => array_map(fn (object $migration) => $migration->up(), $migrations);

    array_map(fn (object $migration) => $migration->down(), array_reverse($migrations));

    expect(Schema::hasTable('thread_notes'))->toBeFalse();
    foreach ($columns as [$table, $column]) {
        expect(Schema::hasColumn($table, $column))->toBeFalse("{$table}.{$column}");
    }

    $up();
    Schema::table('thread_notes', function (Blueprint $table) {
        $table->dropForeign(['outcome_task_run_id']);
        $table->dropIndex(['send_key']);
        $table->dropIndex(['thread_id', 'state']);
    });
    Schema::table('threads', fn (Blueprint $table) => $table->dropColumn('last_note_number'));
    Schema::table('thread_turn_messages', fn (Blueprint $table) => $table->dropColumn('note_set'));
    $up();
    $up();

    $indexes = collect(Schema::getIndexes('thread_notes'))->map(fn (array $index): array => [$index['unique'], $index['columns']]);

    expect(collect(Schema::getForeignKeys('thread_notes'))->pluck('columns')->all())->toContain(['thread_id'], ['author_user_id'], ['outcome_task_run_id'])
        ->and($indexes->all())->toContain([true, ['thread_id', 'number']], [false, ['thread_id', 'state']], [false, ['send_key']]);
    foreach ($columns as [$table, $column]) {
        expect(Schema::hasColumn($table, $column))->toBeTrue("{$table}.{$column}");
    }
});
