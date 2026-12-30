<?php

use App\Models\Repository;
use Illuminate\Support\Facades\Schema;

it('adds the preview policy column as off for existing repositories and survives a second run in both directions', function () {
    $migration = require database_path('migrations/2026_12_29_000001_add_preview_notes_policy_rewrite_enabled_to_repositories_table.php');
    $repository = Repository::factory()->create();

    $migration->down();
    $migration->down();
    expect(Schema::hasColumn('repositories', 'preview_notes_policy_rewrite_enabled'))->toBeFalse();

    $migration->up();
    $migration->up();
    expect($repository->fresh()->preview_notes_policy_rewrite_enabled)->toBeFalse();
});
