<?php

use App\Models\PendingSteeringMessage;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const NOTES_TABLE_MIGRATION = '2026_12_26_000001_create_thread_notes_table.php';
const NOTE_SET_MIGRATION = '2026_12_26_000002_add_note_set_to_message_tables.php';
const LAST_NOTE_NUMBER_MIGRATION = '2026_12_26_000003_add_last_note_number_to_threads_table.php';

function noteMigration(string $file): object
{
    return require database_path('migrations/' . $file);
}

it('creates the notes table with its keys and indexes', function () {
    $foreignKeys = collect(Schema::getForeignKeys('thread_notes'))->pluck('columns');
    $indexes = collect(Schema::getIndexes('thread_notes'));

    expect($foreignKeys->all())->toContain(['thread_id'], ['author_user_id'], ['outcome_task_run_id'])
        ->and($indexes->contains(fn (array $index): bool => $index['unique'] && $index['columns'] === ['thread_id', 'number']))->toBeTrue()
        ->and($indexes->contains(fn (array $index): bool => ! $index['unique'] && $index['columns'] === ['thread_id', 'state']))->toBeTrue()
        ->and($indexes->contains(fn (array $index): bool => $index['columns'] === ['send_key']))->toBeTrue()
        ->and(Schema::hasColumn('pending_steering_messages', 'note_set'))->toBeTrue()
        ->and(Schema::hasColumn('thread_turn_messages', 'note_set'))->toBeTrue()
        ->and(Schema::hasColumn('threads', 'last_note_number'))->toBeTrue();
});

it('runs each step-6 migration twice without error', function () {
    Schema::table('thread_notes', function (Blueprint $table) {
        $table->dropForeign(['outcome_task_run_id']);
        $table->dropIndex(['send_key']);
        $table->dropIndex(['thread_id', 'state']);
    });
    Schema::table('threads', fn (Blueprint $table) => $table->dropColumn('last_note_number'));
    Schema::table('thread_turn_messages', fn (Blueprint $table) => $table->dropColumn('note_set'));

    foreach ([NOTES_TABLE_MIGRATION, NOTE_SET_MIGRATION, LAST_NOTE_NUMBER_MIGRATION] as $file) {
        noteMigration($file)->up();
    }

    $indexes = collect(Schema::getIndexes('thread_notes'));

    expect(collect(Schema::getForeignKeys('thread_notes'))->pluck('columns')->all())->toContain(['outcome_task_run_id'])
        ->and($indexes->contains(fn (array $index): bool => $index['columns'] === ['send_key']))->toBeTrue()
        ->and($indexes->contains(fn (array $index): bool => $index['columns'] === ['thread_id', 'state']))->toBeTrue()
        ->and(Schema::hasColumn('thread_turn_messages', 'note_set'))->toBeTrue()
        ->and(Schema::hasColumn('threads', 'last_note_number'))->toBeTrue();

    foreach ([NOTES_TABLE_MIGRATION, NOTE_SET_MIGRATION, LAST_NOTE_NUMBER_MIGRATION] as $file) {
        noteMigration($file)->up();
    }
});

it('rolls each step-6 migration back', function () {
    foreach ([LAST_NOTE_NUMBER_MIGRATION, NOTE_SET_MIGRATION, NOTES_TABLE_MIGRATION] as $file) {
        noteMigration($file)->down();
    }

    expect(Schema::hasTable('thread_notes'))->toBeFalse()
        ->and(Schema::hasColumn('threads', 'last_note_number'))->toBeFalse()
        ->and(Schema::hasColumn('pending_steering_messages', 'note_set'))->toBeFalse()
        ->and(Schema::hasColumn('thread_turn_messages', 'note_set'))->toBeFalse();

    foreach ([NOTES_TABLE_MIGRATION, NOTE_SET_MIGRATION, LAST_NOTE_NUMBER_MIGRATION] as $file) {
        noteMigration($file)->up();
    }

    expect(Schema::hasTable('thread_notes'))->toBeTrue()
        ->and(Schema::hasColumn('threads', 'last_note_number'))->toBeTrue()
        ->and(Schema::hasColumn('thread_turn_messages', 'note_set'))->toBeTrue();
});

it('keeps existing threads and messages', function () {
    $thread = Thread::factory()->create();
    $turnMessage = ThreadTurnMessage::factory()->create();

    expect($thread->fresh()->last_note_number)->toBe(0)
        ->and($turnMessage->fresh()->note_set)->toBeNull()
        ->and(DB::table('pending_steering_messages')->whereNotNull('note_set')->count())->toBe(0)
        ->and(PendingSteeringMessage::query()->count())->toBe(0);
});
