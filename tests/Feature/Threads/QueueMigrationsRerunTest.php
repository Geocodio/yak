<?php

use App\Models\PendingSteeringMessage;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

const PENDING_QUEUE_MIGRATION = '2026_12_23_000001_add_queue_columns_to_pending_steering_messages_table.php';
const THREAD_PAUSE_MIGRATION = '2026_12_23_000002_add_queue_pause_to_threads_table.php';

function queueMigration(string $file): object
{
    return require database_path('migrations/' . $file);
}

it('adds the queue columns and backfills channel rows queued on a task chain', function () {
    [, $task] = threadWithTask();
    $channelRow = PendingSteeringMessage::queueFor($task, 'Please rename it', 'slack', authorName: 'Jonas Lund');
    $threadRow = PendingSteeringMessage::queueFor($task, 'Also add a test', 'thread');
    $threadRow->forceFill(['uuid' => (string) Str::uuid()])->save();
    DB::table('pending_steering_messages')->update(['starts_as' => null]);

    queueMigration(PENDING_QUEUE_MIGRATION)->up();

    expect(Schema::hasColumn('pending_steering_messages', 'position'))->toBeTrue()
        ->and($channelRow->refresh()->starts_as)->toBe(PendingSteeringMessage::STARTS_AS_FOLLOW_UP_TASK)
        ->and($threadRow->refresh()->starts_as)->toBeNull()
        ->and($threadRow->position)->toBeNull();
});

it('runs both queue migrations again after a partial failure', function () {
    Schema::table('pending_steering_messages', fn (Blueprint $table) => $table->dropColumn('starts_as'));
    Schema::table('threads', fn (Blueprint $table) => $table->dropColumn('queue_paused_reason'));

    queueMigration(PENDING_QUEUE_MIGRATION)->up();
    queueMigration(THREAD_PAUSE_MIGRATION)->up();
    queueMigration(PENDING_QUEUE_MIGRATION)->up();
    queueMigration(THREAD_PAUSE_MIGRATION)->up();

    expect(Schema::hasColumns('pending_steering_messages', ['position', 'starts_as']))->toBeTrue()
        ->and(Schema::hasColumns('threads', ['queue_paused_reason', 'queue_paused_by_user_id', 'queue_paused_at']))->toBeTrue()
        ->and(collect(Schema::getForeignKeys('threads'))->pluck('columns')->filter(fn (array $columns): bool => $columns === ['queue_paused_by_user_id']))->toHaveCount(1);
});

it('rolls both back', function () {
    queueMigration(THREAD_PAUSE_MIGRATION)->down();
    queueMigration(PENDING_QUEUE_MIGRATION)->down();
    queueMigration(THREAD_PAUSE_MIGRATION)->down();

    expect(Schema::hasColumn('pending_steering_messages', 'position'))->toBeFalse()
        ->and(Schema::hasColumn('pending_steering_messages', 'starts_as'))->toBeFalse()
        ->and(Schema::hasColumn('threads', 'queue_paused_reason'))->toBeFalse()
        ->and(Schema::hasColumn('threads', 'queue_paused_by_user_id'))->toBeFalse()
        ->and(Schema::hasColumn('threads', 'queue_paused_at'))->toBeFalse()
        ->and(collect(Schema::getForeignKeys('threads'))->pluck('columns')->contains(['queue_paused_by_user_id']))->toBeFalse();
});
