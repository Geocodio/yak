<?php

use App\Models\Repository;
use Illuminate\Support\Facades\Schema;

const PREVIEW_NOTES_POLICY_MIGRATION = '2026_12_29_000001_add_preview_notes_policy_rewrite_enabled_to_repositories_table.php';

function previewNotesPolicyMigration(): object
{
    return require database_path('migrations/' . PREVIEW_NOTES_POLICY_MIGRATION);
}

it('adds the column with false for existing repositories', function () {
    $repository = Repository::factory()->create();

    previewNotesPolicyMigration()->down();
    expect(Schema::hasColumn('repositories', 'preview_notes_policy_rewrite_enabled'))->toBeFalse();

    previewNotesPolicyMigration()->up();

    expect(Schema::hasColumn('repositories', 'preview_notes_policy_rewrite_enabled'))->toBeTrue()
        ->and($repository->fresh()->preview_notes_policy_rewrite_enabled)->toBeFalse();
});

it('runs again after a partial run', function () {
    previewNotesPolicyMigration()->up();
    previewNotesPolicyMigration()->up();

    expect(Schema::hasColumn('repositories', 'preview_notes_policy_rewrite_enabled'))->toBeTrue();
});

it('rolls back', function () {
    previewNotesPolicyMigration()->down();
    previewNotesPolicyMigration()->down();

    expect(Schema::hasColumn('repositories', 'preview_notes_policy_rewrite_enabled'))->toBeFalse();
});
