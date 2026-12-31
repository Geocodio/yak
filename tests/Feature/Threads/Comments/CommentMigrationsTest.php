<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

it('creates the comment schema, finishes a partial attempt, runs twice and rolls back', function (): void {
    $table = require database_path('migrations/2026_12_24_000001_create_thread_comments_table.php');
    $column = require database_path('migrations/2026_12_24_000002_add_first_comment_at_to_threads_table.php');
    $schema = function (): array {
        $indexes = collect(Schema::getIndexes('thread_comments'));
        $has = fn (array $columns, bool $isUnique): bool => $indexes->contains(fn (array $index): bool => $index['columns'] === $columns && $index['unique'] === $isUnique);

        return [
            'foreignKeys' => collect(Schema::getForeignKeys('thread_comments'))->pluck('columns')->flatten()->sort()->values()->all(),
            'uniqueSendKey' => $has(['thread_id', 'send_key'], true),
            'deliveryIndex' => $has(['thread_id', 'delivered_task_run_id'], false),
            'firstCommentAt' => Schema::hasColumn('threads', 'first_comment_at'),
        ];
    };
    $complete = ['foreignKeys' => ['author_user_id', 'delivered_task_run_id', 'thread_id'], 'uniqueSendKey' => true, 'deliveryIndex' => true, 'firstCommentAt' => true];

    expect($schema())->toBe($complete);

    Schema::table('thread_comments', function (Blueprint $comments): void {
        $comments->dropForeign(['delivered_task_run_id']);
        $comments->dropIndex(['thread_id', 'delivered_task_run_id']);
    });
    Schema::table('threads', fn (Blueprint $threads) => $threads->dropColumn('first_comment_at'));

    foreach ([1, 2] as $attempt) {
        $table->up();
        $column->up();
    }

    expect($schema())->toBe($complete);

    $column->down();
    $table->down();

    expect(Schema::hasTable('thread_comments'))->toBeFalse()
        ->and(Schema::hasColumn('threads', 'first_comment_at'))->toBeFalse();

    $table->up();
    $column->up();

    expect($schema())->toBe($complete);
});
