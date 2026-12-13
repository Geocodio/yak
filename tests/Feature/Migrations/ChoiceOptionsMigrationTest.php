<?php

use Illuminate\Support\Facades\Schema;

it('adds the choice options column and runs twice without an error', function () {
    $migration = require database_path('migrations/2026_12_31_000007_add_choice_options_to_thread_decisions.php');

    $migration->up();
    $migration->up();

    expect(Schema::hasColumn('thread_decisions', 'choice_options'))->toBeTrue();
});
