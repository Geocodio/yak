<?php

use App\Enums\DeploymentStatus;
use App\Models\BranchDeployment;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;

beforeEach(function (): void {
    $this->actingAs(User::factory()->create());
});

test('the environment rows show the pull request badge and the deployment host', function () {
    $thread = Thread::factory()->create(['branch' => 'yak/importer', 'repo' => 'acme/widgets']);
    YakTask::factory()->success()->create(['thread_id' => $thread->id, 'pr_url' => 'https://github.com/acme/widgets/pull/12']);
    $repository = Repository::factory()->create(['slug' => 'acme/widgets']);
    BranchDeployment::factory()->create([
        'repository_id' => $repository->id,
        'branch_name' => 'yak/importer',
        'hostname' => 'importer.preview.example.com',
        'status' => DeploymentStatus::Running,
    ]);

    visit(route('threads.show', $thread))
        ->assertSeeIn('[data-testid="environment-pull-request"]', '#12')
        ->assertSeeIn('[data-testid="environment-pull-request"]', 'Open')
        ->assertSeeIn('[data-testid="environment-deployment"]', 'importer.preview.example.com')
        ->assertSeeIn('[data-testid="environment-branch"]', 'yak/importer');
});

test('the environment leaves out rows that have no value', function () {
    $thread = Thread::factory()->create();

    visit(route('threads.show', $thread))
        ->assertMissing('[data-testid="environment-pull-request"]')
        ->assertMissing('[data-testid="environment-deployment"]');
});

test('a shared thread says whose Claude account it runs on', function () {
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $thread = Thread::factory()->create(['shared_work_started_at' => now(), 'claude_account_id' => ClaudeAccount::factory()->create(['owner_user_id' => $priya->id])->id]);

    visit(route('threads.show', $thread))->wait(1)
        ->click('[data-testid="overview-fold-summary"]')
        ->assertSeeIn('[data-testid="environment-account"]', "Runs on Priya's Claude account.")
        ->assertSeeIn('[data-testid="environment-account"]', 'Requests from everyone use it.')
        ->screenshot(filename: 'task-8-account-note')
        ->assertNoJavaScriptErrors();
});
