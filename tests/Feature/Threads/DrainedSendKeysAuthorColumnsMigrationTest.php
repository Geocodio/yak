<?php

use Illuminate\Support\Facades\Schema;

it('adds the author name and source columns and can run again', function () {
    $migration = require database_path('migrations/2026_12_21_000006_add_author_name_and_source_to_drained_send_keys_table.php');

    $migration->up();
    $migration->up();

    expect(Schema::hasColumns('drained_send_keys', ['author_name', 'source']))->toBeTrue();

    $migration->down();
    $migration->down();

    expect(Schema::hasColumn('drained_send_keys', 'author_name'))->toBeFalse()
        ->and(Schema::hasColumn('drained_send_keys', 'source'))->toBeFalse();

    $migration->up();
    expect(Schema::hasColumns('drained_send_keys', ['author_name', 'source']))->toBeTrue();
});
