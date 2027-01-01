<?php

use App\Models\Automation;
use App\Models\BranchDeployment;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\ReviewCopy;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('marks the automations that exist already as private when they run on a personal account', function () {
    [$jane, $priya] = User::factory()->count(2)->create();
    $shared = ClaudeAccount::factory()->system()->create(['is_default' => true]);
    $personal = ClaudeAccount::factory()->create(['owner_user_id' => $jane->id, 'is_default' => true]);
    $private = [
        Automation::factory()->create(['created_by_user_id' => $jane->id, 'claude_account_id' => $personal->id])->id,
        Automation::factory()->create(['created_by_user_id' => $jane->id, 'claude_account_id' => null])->id,
    ];
    Automation::factory()->create(['created_by_user_id' => $jane->id, 'claude_account_id' => $shared->id]);
    Automation::factory()->create(['created_by_user_id' => $priya->id, 'claude_account_id' => null]);
    Automation::factory()->create(['created_by_user_id' => null, 'claude_account_id' => null]);
    $migration = require database_path('migrations/2026_12_31_000019_add_is_private_to_automations.php');

    $migration->down();
    $migration->up();
    $migration->up();

    expect(DB::table('automations')->where('is_private', true)->orderBy('id')->pluck('id')->all())->toBe($private);
});

it('goes back to unique names of connections without the removed ones', function () {
    Connection::factory()->create(['name' => 'Billing', 'slug' => 'billing'])->delete();
    $kept = Connection::factory()->create(['name' => 'Billing', 'slug' => 'billing-2']);
    $migration = require database_path('migrations/2026_12_31_000021_keep_removed_connections.php');

    $migration->down();
    $migration->down();
    expect(DB::table('connections')->pluck('id')->all())->toBe([$kept->id])->and(Schema::hasIndex('connections', ['name'], 'unique'))->toBeTrue();

    $migration->up();
    $migration->up();
    expect(Schema::hasColumn('connections', 'deleted_at'))->toBeTrue()->and(Schema::hasIndex('connections', ['name'], 'unique'))->toBeFalse();
});

it('takes the running copies of reviewers away with their owner, and keeps the previews', function () {
    ReviewCopy::factory()->running()->create();
    $preview = BranchDeployment::factory()->create();
    $migration = require database_path('migrations/2027_01_31_000001_add_review_copies_and_cases.php');

    $migration->down();
    expect(DB::table('branch_deployments')->pluck('id')->all())->toBe([$preview->id]);

    $migration->up();
    expect(Schema::hasColumn('branch_deployments', 'review_user_id'))->toBeTrue();
});

it('adds its column twice and takes it away twice', function (string $file, string $table, string $column) {
    $migration = require database_path("migrations/{$file}.php");
    $migration->up();
    expect(Schema::hasColumn($table, $column))->toBeTrue();

    $migration->down();
    $migration->down();
    expect(Schema::hasColumn($table, $column))->toBeFalse();

    $migration->up();
    expect(Schema::hasColumn($table, $column))->toBeTrue();
})->with([
    ['2026_12_31_000022_add_task_run_id_to_stack_thread_messages', 'stack_thread_messages', 'task_run_id'],
    ['2026_12_31_000023_add_consent_to_automation_runs', 'automation_runs', 'allowed_writes'],
    ['2026_12_31_000023_add_consent_to_automation_runs', 'automation_runs', 'acts_for_user_id'],
]);
