<?php

use App\Models\PendingSteeringMessage;
use App\Models\ThreadTurnMessage;
use App\Models\YakTask;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const DECISIONS_TABLE_MIGRATION = '2026_12_30_000001_create_thread_decisions_table.php';
const DECISION_CARD_MIGRATION = '2026_12_30_000002_add_decision_to_message_tables.php';

function decisionMigration(string $file): object
{
    return require database_path('migrations/' . $file);
}

it('creates the decisions table and the decision columns', function () {
    expect(Schema::hasColumns('thread_decisions', [
        'id', 'thread_id', 'raised_by_user_id', 'raised_by_name', 'task_run_id', 'first_task_run_id', 'first_user_id', 'first_name', 'first_text', 'first_is_done',
        'second_user_id', 'second_name', 'second_source', 'second_text', 'pending_steering_message_id', 'reason', 'output_kind', 'artifact_id', 'artifact_version',
        'state', 'choice', 'decided_by_user_id', 'decided_at', 'preferences', 'pick', 'mix_text', 'picked_by_user_id', 'picked_at', 'event_sequence', 'created_at', 'updated_at',
    ]))->toBeTrue()
        ->and(Schema::hasColumn('pending_steering_messages', 'decision'))->toBeTrue()
        ->and(Schema::hasColumn('thread_turn_messages', 'decision'))->toBeTrue()
        ->and(collect(Schema::getIndexes('thread_decisions'))->contains(fn (array $index): bool => $index['columns'] === ['thread_id', 'state']))->toBeTrue();

    $card = ['id' => 7, 'role' => 'request', 'choice' => 'second', 'pick' => null, 'decidedBy' => 'Sam Example', 'firstName' => 'Priya Nair', 'firstUserId' => 1, 'firstText' => 'Make the board blue.', 'secondName' => 'Jonas Lund', 'secondUserId' => 2, 'fileName' => null, 'variantA' => null, 'variantB' => null];
    $root = YakTask::factory()->create();
    $pending = PendingSteeringMessage::query()->create(['root_task_id' => $root->id, 'text' => 'Make it red.', 'source' => 'thread', 'decision' => $card]);

    expect($pending->fresh()->decision)->toBe($card);
});

it('runs again after a partial failure', function () {
    Schema::table('thread_turn_messages', fn (Blueprint $table) => $table->dropColumn('decision'));

    decisionMigration(DECISION_CARD_MIGRATION)->up();

    expect(Schema::hasColumn('thread_turn_messages', 'decision'))->toBeTrue()
        ->and(Schema::hasColumn('pending_steering_messages', 'decision'))->toBeTrue();

    decisionMigration(DECISIONS_TABLE_MIGRATION)->up();
    decisionMigration(DECISIONS_TABLE_MIGRATION)->up();

    expect(Schema::hasTable('thread_decisions'))->toBeTrue();
});

it('rolls back', function () {
    decisionMigration(DECISION_CARD_MIGRATION)->down();
    decisionMigration(DECISIONS_TABLE_MIGRATION)->down();

    expect(Schema::hasTable('thread_decisions'))->toBeFalse()
        ->and(Schema::hasColumn('pending_steering_messages', 'decision'))->toBeFalse()
        ->and(Schema::hasColumn('thread_turn_messages', 'decision'))->toBeFalse();

    decisionMigration(DECISIONS_TABLE_MIGRATION)->up();
    decisionMigration(DECISION_CARD_MIGRATION)->up();

    expect(Schema::hasTable('thread_decisions'))->toBeTrue()
        ->and(Schema::hasColumn('thread_turn_messages', 'decision'))->toBeTrue();
});

it('keeps rows written before', function () {
    Schema::table('pending_steering_messages', fn (Blueprint $table) => $table->dropColumn('decision'));
    Schema::table('thread_turn_messages', fn (Blueprint $table) => $table->dropColumn('decision'));

    $root = YakTask::factory()->create();
    DB::table('pending_steering_messages')->insert(['root_task_id' => $root->id, 'text' => 'Earlier request.', 'source' => 'thread', 'mode' => 'queue', 'created_at' => now(), 'updated_at' => now()]);
    $turnMessage = ThreadTurnMessage::factory()->create(['text' => 'Earlier turn.']);

    decisionMigration(DECISION_CARD_MIGRATION)->up();

    expect(PendingSteeringMessage::query()->where('text', 'Earlier request.')->firstOrFail()->decision)->toBeNull()
        ->and($turnMessage->fresh()->text)->toBe('Earlier turn.')
        ->and($turnMessage->fresh()->decision)->toBeNull();
});
