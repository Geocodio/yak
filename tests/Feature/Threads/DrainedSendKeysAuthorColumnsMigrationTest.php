<?php

use Illuminate\Support\Facades\Schema;

function foldedSenderColumnsExist(): bool
{
    return Schema::hasColumns('drained_send_keys', ['author_name', 'source']);
}

it('adds the folded sender columns and can run again', function () {
    $migration = require database_path('migrations/2026_12_21_000006_add_author_name_and_source_to_drained_send_keys_table.php');

    $migration->up();
    $migration->up();

    expect(foldedSenderColumnsExist())->toBeTrue();
});

it('drops the folded sender columns and adds them again', function () {
    $migration = require database_path('migrations/2026_12_21_000006_add_author_name_and_source_to_drained_send_keys_table.php');

    $migration->down();
    $migration->down();

    expect(Schema::hasColumn('drained_send_keys', 'author_name'))->toBeFalse()
        ->and(Schema::hasColumn('drained_send_keys', 'source'))->toBeFalse();

    $migration->up();

    expect(foldedSenderColumnsExist())->toBeTrue();
});

it('adds the senders recorded mark to tasks and removes it again', function () {
    $migration = require database_path('migrations/2026_12_21_000008_add_senders_recorded_at_to_tasks_table.php');

    $migration->down();
    $migration->down();

    expect(Schema::hasColumn('tasks', 'senders_recorded_at'))->toBeFalse();

    $migration->up();
    $migration->up();

    expect(Schema::hasColumn('tasks', 'senders_recorded_at'))->toBeTrue();
});
