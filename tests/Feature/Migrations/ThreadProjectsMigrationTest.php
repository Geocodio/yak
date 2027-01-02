<?php

use Illuminate\Support\Facades\Schema;

it('rolls the project columns of threads and Linear issues back and adds them again', function (): void {
    $migration = require database_path('migrations/2027_01_28_000002_add_project_to_threads_and_linear_issues.php');

    $migration->down();

    expect(Schema::hasColumn('threads', 'project_id'))->toBeFalse()
        ->and(Schema::hasColumn('thread_linear_issues', 'linear_project_id'))->toBeFalse();

    $migration->up();

    expect(Schema::hasColumn('threads', 'project_id'))->toBeTrue()
        ->and(Schema::hasIndex('thread_linear_issues', ['linear_project_id']))->toBeTrue();
});
