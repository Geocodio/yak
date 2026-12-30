<?php

use App\Models\PendingSteeringMessage;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require_once __DIR__ . '/QueueRewriteHelpers.php';

// Changing the schema ends the test's transaction on MariaDB, so these tests create no rows before it and put the
// schema back.

function queueRewriteMigration(string $file): object
{
    return require database_path("migrations/{$file}.php");
}

it('backfills channel rows queued on a task chain as follow-up tasks, and no other row', function () {
    [, , $task] = queueRewriteThread();
    $channel = queueRewriteMessage($task, 'Please rename it', source: 'slack');
    $thread = queueRewriteMessage($task, 'Also add a test');
    $fromTurn = queueRewriteMessage($task, 'Steered from a turn', source: 'linear');
    $fromTurn->forceFill(['uuid' => (string) Str::uuid()])->save();
    DB::table('pending_steering_messages')->update(['starts_as' => null]);

    queueRewriteMigration('2026_12_23_000001_add_queue_columns_to_pending_steering_messages_table')->up();

    expect($channel->fresh()->starts_as)->toBe(PendingSteeringMessage::STARTS_AS_FOLLOW_UP_TASK)
        ->and($thread->fresh()->starts_as)->toBeNull()
        ->and($fromTurn->fresh()->starts_as)->toBeNull();
});

// One test for all four: after a schema change MariaDB migrates the whole database again for the next test.
it('rolls the queue migrations back and runs them again, also twice and after a partial run', function () {
    $foreignKeys = fn (): int => collect(Schema::getForeignKeys('threads'))->where('columns', ['queue_paused_by_user_id'])->count();

    expect($foreignKeys())->toBe(1);

    foreach ([
        ['2026_12_23_000001_add_queue_columns_to_pending_steering_messages_table', 'pending_steering_messages', ['starts_as', 'position']],
        ['2026_12_23_000002_add_queue_pause_to_threads_table', 'threads', ['queue_paused_reason', 'queue_paused_by_user_id', 'queue_paused_at']],
        ['2026_12_21_000006_add_author_name_and_source_to_drained_send_keys_table', 'drained_send_keys', ['author_name', 'source']],
        ['2026_12_21_000008_add_senders_recorded_at_to_tasks_table', 'tasks', ['senders_recorded_at']],
    ] as [$file, $table, $columns]) {
        $migration = queueRewriteMigration($file);
        $migration->down();
        $migration->down();

        foreach ($columns as $column) {
            expect(Schema::hasColumn($table, $column))->toBeFalse();
        }

        // The first column is already there, as after a run that stopped midway.
        if (count($columns) > 1) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->string($columns[0])->nullable());
        }

        $migration->up();
        $migration->up();

        expect(Schema::hasColumns($table, $columns))->toBeTrue();
    }

    expect($foreignKeys())->toBe(1);
});
