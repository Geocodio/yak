<?php

use App\Models\Repository;
use App\Models\Thread;
use Illuminate\Support\Facades\Schema;

const REDESIGN_MIGRATIONS = [
    '2027_01_01_000001_add_redesign_columns.php',
    '2027_01_01_000002_create_thread_plans_tables.php',
    '2027_01_01_000003_create_connections_tables.php',
    '2027_01_01_000004_create_automations_tables.php',
];

it('creates every new table and column', function () {
    $tables = ['thread_plans', 'thread_plan_parts', 'connections', 'connection_users', 'connection_credentials', 'connection_calls', 'thread_connection_uses', 'thread_connection_requests', 'automations', 'automation_runs'];

    foreach ($tables as $table) {
        expect(Schema::hasTable($table))->toBeTrue("missing table {$table}");
    }

    expect(Schema::hasColumns('threads', [
        'title_source', 'opens_pull_request', 'steps', 'open_questions', 'failure_retries', 'waiting_priority_at', 'walkthrough_requested_at',
        'walkthrough_interruptions', 'all_ready_notified_at', 'continued_from_thread_id', 'automation_run_id', 'close_reason', 'page_revision',
    ]))->toBeTrue()
        ->and(Schema::hasColumns('thread_repositories', ['additions', 'deletions', 'changed_files', 'merge_reason', 'ci_started_at', 'ci_finished_at']))->toBeTrue()
        ->and(Schema::hasColumn('repositories', 'is_workspace'))->toBeTrue()
        ->and(Schema::hasColumn('email_messages', 'forward_fingerprint'))->toBeTrue()
        ->and(Schema::hasColumn('thread_decisions', 'kind'))->toBeTrue()
        ->and(Schema::hasColumns('artifacts', ['width', 'height']))->toBeTrue()
        ->and(Schema::hasColumn('thread_tool_calls', 'pending_at'))->toBeTrue()
        ->and(Schema::hasColumns('thread_plans', ['thread_id', 'headline', 'waits_for_approval', 'needs_joint_test', 'started_at', 'requested_by_user_id', 'started_by_user_id', 'joint_test_state', 'joint_test_summary', 'joint_test_tries', 'checklist']))->toBeTrue()
        ->and(Schema::hasColumns('thread_plan_parts', ['thread_plan_id', 'key', 'position', 'name', 'title', 'repo', 'brief', 'model', 'effort', 'merge_after', 'why', 'child_thread_id', 'start_error', 'left_out_at']))->toBeTrue()
        ->and(Schema::hasColumns('connections', ['public_id', 'name', 'slug', 'kind', 'url', 'auth', 'account_mode', 'access', 'is_sensitive', 'allowed_tools', 'tools', 'tools_checked_at', 'last_error', 'oauth_client', 'is_active', 'created_by_user_id']))->toBeTrue()
        ->and(Schema::hasColumns('automations', ['public_id', 'trigger', 'schedule', 'call_token_hash', 'check', 'tell_user_ids', 'allowed_writes', 'daily_limit', 'is_draft', 'next_run_at', 'check_state', 'thread_id']))->toBeTrue()
        ->and(Schema::hasColumns('automation_runs', ['automation_id', 'reason', 'state', 'headline', 'reading', 'payload', 'incident_key', 'started_at', 'finished_at']))->toBeTrue();
});

it('runs the migrations twice without an error', function () {
    foreach ([...REDESIGN_MIGRATIONS, ...REDESIGN_MIGRATIONS] as $file) {
        (require database_path('migrations/' . $file))->up();
    }

    expect(Schema::hasTable('automation_runs'))->toBeTrue()
        ->and(Schema::hasColumn('threads', 'page_revision'))->toBeTrue();
});

it('keeps the title of every thread that exists before the title source column', function () {
    $migration = require database_path('migrations/2027_01_01_000001_add_redesign_columns.php');
    $migration->down();
    expect(Schema::hasColumn('thread_repositories', 'merge_reason'))->toBeTrue();
    $threadId = Thread::factory()->create(['title' => 'My own name'])->id;

    $migration->up();

    expect(DB::table('threads')->where('id', $threadId)->value('title_source'))->toBe('typed');
});

it('marks the workspace repository again after the migrations went down and up', function () {
    Repository::workspace()->forceFill(['is_workspace' => false])->save();

    (require database_path('migrations/2027_01_01_000101_create_workspace_repository.php'))->up();

    expect(Repository::workspace()->fresh()->is_workspace)->toBeTrue();
});
