<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

const COMMENTS_TABLE_MIGRATION = '2026_12_24_000001_create_thread_comments_table.php';
const FIRST_COMMENT_MIGRATION = '2026_12_24_000002_add_first_comment_at_to_threads_table.php';

function commentMigration(string $file): object
{
    return require database_path('migrations/' . $file);
}

it('creates the comments table with its keys and indexes', function () {
    $foreignKeys = collect(Schema::getForeignKeys('thread_comments'))->pluck('columns');
    $indexes = collect(Schema::getIndexes('thread_comments'));

    expect($foreignKeys->all())->toContain(['thread_id'], ['author_user_id'], ['delivered_task_run_id'])
        ->and($indexes->contains(fn (array $index): bool => $index['unique'] && $index['columns'] === ['thread_id', 'send_key']))->toBeTrue()
        ->and($indexes->contains(fn (array $index): bool => ! $index['unique'] && $index['columns'] === ['thread_id', 'delivered_task_run_id']))->toBeTrue()
        ->and(Schema::hasColumn('threads', 'first_comment_at'))->toBeTrue();
});

it('runs again after a partial first attempt', function () {
    Schema::table('thread_comments', function (Blueprint $table) {
        $table->dropForeign(['delivered_task_run_id']);
        $table->dropIndex(['thread_id', 'delivered_task_run_id']);
    });
    Schema::table('threads', fn (Blueprint $table) => $table->dropColumn('first_comment_at'));

    commentMigration(COMMENTS_TABLE_MIGRATION)->up();
    commentMigration(FIRST_COMMENT_MIGRATION)->up();

    $indexes = collect(Schema::getIndexes('thread_comments'));

    expect(collect(Schema::getForeignKeys('thread_comments'))->pluck('columns')->all())->toContain(['delivered_task_run_id'])
        ->and($indexes->contains(fn (array $index): bool => $index['columns'] === ['thread_id', 'delivered_task_run_id']))->toBeTrue()
        ->and(Schema::hasColumn('threads', 'first_comment_at'))->toBeTrue();

    commentMigration(COMMENTS_TABLE_MIGRATION)->up();
    commentMigration(FIRST_COMMENT_MIGRATION)->up();
});

it('rolls back and migrates again', function () {
    commentMigration(FIRST_COMMENT_MIGRATION)->down();
    commentMigration(COMMENTS_TABLE_MIGRATION)->down();

    expect(Schema::hasTable('thread_comments'))->toBeFalse()
        ->and(Schema::hasColumn('threads', 'first_comment_at'))->toBeFalse();

    commentMigration(COMMENTS_TABLE_MIGRATION)->up();
    commentMigration(FIRST_COMMENT_MIGRATION)->up();

    expect(Schema::hasTable('thread_comments'))->toBeTrue()
        ->and(Schema::hasColumn('threads', 'first_comment_at'))->toBeTrue();
});
