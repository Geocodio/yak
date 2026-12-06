<?php

use App\Models\Thread;
use App\Models\ThreadView;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const READ_POSITION_MIGRATION = '2026_12_25_000001_add_last_read_sequence_to_thread_views_table.php';

function readPositionMigration(): object
{
    return require database_path('migrations/' . READ_POSITION_MIGRATION);
}

it('adds the read position column', function () {
    $column = collect(Schema::getColumns('thread_views'))->firstWhere('name', 'last_read_sequence');

    expect($column)->not->toBeNull()
        ->and($column['nullable'])->toBeTrue();
});

it('keeps existing rows and leaves their position empty', function () {
    readPositionMigration()->down();
    $user = User::factory()->create();
    $thread = Thread::factory()->create();
    $seenAt = now()->subDay()->startOfSecond();
    DB::table('thread_views')->insert(['user_id' => $user->id, 'thread_id' => $thread->id, 'last_seen_at' => $seenAt, 'created_at' => $seenAt, 'updated_at' => $seenAt]);

    readPositionMigration()->up();

    $view = ThreadView::query()->where('user_id', $user->id)->firstOrFail();
    expect($view->last_seen_at->equalTo($seenAt))->toBeTrue()
        ->and($view->last_read_sequence)->toBeNull();
});

it('runs again after a partial first attempt', function () {
    readPositionMigration()->up();
    readPositionMigration()->up();

    expect(Schema::hasColumn('thread_views', 'last_read_sequence'))->toBeTrue();
});

it('rolls back and migrates again', function () {
    readPositionMigration()->down();
    expect(Schema::hasColumn('thread_views', 'last_read_sequence'))->toBeFalse();

    readPositionMigration()->down();
    readPositionMigration()->up();

    expect(Schema::hasColumn('thread_views', 'last_read_sequence'))->toBeTrue();
});
