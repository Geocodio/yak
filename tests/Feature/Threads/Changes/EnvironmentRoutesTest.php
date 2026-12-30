<?php

use App\Enums\DeploymentStatus;
use App\Models\BranchDeployment;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;

beforeEach(function () {
    $this->freezeSecond();
    $this->viewer = User::factory()->create(['name' => 'Priya Nair']);
    $this->actingAs($this->viewer);
    $this->environment = fn (Thread $thread) => $this->getJson(route('threads.environment.show', $thread))->assertOk();
});

it('answers empty values for a thread that has nothing yet', function () {
    config(['yak.threads.pause_to_stop_minutes' => '17']);
    $thread = Thread::factory()->create(['branch' => null, 'model' => null, 'effort' => null, 'claude_account_id' => null, 'created_by_user_id' => null]);

    ($this->environment)($thread)->assertExactJson([
        'sandbox' => ['state' => $thread->sandbox_state->value, 'stateChangedAt' => $thread->sandbox_state_changed_at?->toIso8601String()],
        'branch' => null,
        'pullRequest' => null,
        'deployment' => null,
        'account' => null,
        'accountOptions' => null,
        'finishingAccount' => null,
        'model' => null,
        'effort' => null,
        'startedBy' => null,
        'stoppedAfterMinutes' => 17,
        'repositories' => [],
        'notUploadedDirectories' => [],
    ]);
});

it('shows no pull request for a task whose address has no number', function () {
    $thread = Thread::factory()->create();
    YakTask::factory()->create(['thread_id' => $thread->id, 'pr_url' => 'https://github.com/acme/widgets', 'pr_number' => null]);

    ($this->environment)($thread)->assertJsonPath('pullRequest', null);
});

it('shows the sandbox, branch, pull request, preview, account and who started', function () {
    $creator = User::factory()->create(['name' => 'Ada Lovelace']);
    $account = ClaudeAccount::factory()->create(['owner_user_id' => $this->viewer->id, 'name' => 'Work token', 'secret' => 'sk-ant-oat01-SUPERSECRETVALUE']);
    $widgets = Repository::factory()->create(['slug' => 'acme/widgets']);
    $thread = Thread::factory()->paused()->create([
        'repo' => 'acme/widgets', 'branch' => 'yak/fix-cache', 'model' => 'opus', 'effort' => 'high',
        'claude_account_id' => $account->id, 'created_by_user_id' => $creator->id, 'sandbox_state_changed_at' => now()->subHour(),
    ]);
    $repository = ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/widgets', 'sandbox_path' => '/workspace', 'setup_status' => 'pending']);
    YakTask::factory()->create(['thread_id' => $thread->id, 'pr_url' => 'https://github.com/acme/widgets/pull/41', 'pr_number' => null]);
    YakTask::factory()->create(['thread_id' => $thread->id, 'pr_url' => 'https://github.com/acme/widgets/pull/42', 'pr_number' => null]);
    YakTask::factory()->create(['thread_id' => $thread->id, 'pr_url' => null]);
    $deploy = fn (Repository $of, string $branch, string $hostname) => BranchDeployment::factory()->create(['repository_id' => $of->id, 'branch_name' => $branch, 'hostname' => $hostname, 'status' => DeploymentStatus::Running]);
    $deploy($widgets, 'yak/fix-cache', 'widgets-fix.yak.example.com');
    $deploy($widgets, 'yak/another', 'another.yak.example.com');
    $deploy(Repository::factory()->create(['slug' => 'acme/other']), 'yak/fix-cache', 'other.yak.example.com');

    $response = ($this->environment)($thread)->assertExactJson([
        'sandbox' => ['state' => 'paused', 'stateChangedAt' => now()->subHour()->toIso8601String()],
        'branch' => 'yak/fix-cache',
        'pullRequest' => ['number' => 42, 'url' => 'https://github.com/acme/widgets/pull/42', 'state' => 'open'],
        'deployment' => ['url' => 'https://widgets-fix.yak.example.com', 'status' => 'running'],
        'account' => ['name' => 'Work token', 'kind' => 'setup_token', 'isYours' => true, 'ownerName' => null, 'isShared' => false, 'icon' => 'briefcase', 'color' => 'violet'],
        'accountOptions' => [],
        'finishingAccount' => null,
        'model' => 'opus',
        'effort' => 'high',
        'startedBy' => ['name' => 'Ada Lovelace', 'at' => $thread->created_at->toIso8601String()],
        'stoppedAfterMinutes' => (int) config('yak.threads.pause_to_stop_minutes'),
        'repositories' => [[
            'id' => $repository->id, 'repo' => 'acme/widgets', 'role' => 'primary', 'path' => '/workspace', 'setupStatus' => 'ready',
            'setupError' => null, 'setupOutput' => null, 'addedBy' => $repository->added_by, 'addedAt' => $repository->created_at->toIso8601String(),
            'isDatasetAttached' => true, 'canMakeContextOnly' => false,
        ]],
        'notUploadedDirectories' => [],
    ]);

    expect($response->getContent())->not->toContain('SUPERSECRETVALUE');

    // The pull request recorded on the repository wins over the one of a task.
    $repository->update(['pull_request_url' => 'https://github.com/acme/widgets/pull/50', 'pull_request_number' => 50, 'pull_request_state' => 'merged']);
    ($this->environment)($thread)->assertJsonPath('pullRequest', ['number' => 50, 'url' => 'https://github.com/acme/widgets/pull/50', 'state' => 'merged']);
});

it('describes a teammate\'s Claude account by its owner, never by the name they gave it', function () {
    $owner = User::factory()->create(['name' => 'Ada Lovelace']);
    $account = ClaudeAccount::factory()->create(['owner_user_id' => $owner->id, 'name' => 'Ada private label']);
    $thread = Thread::factory()->create(['claude_account_id' => $account->id]);

    ($this->environment)($thread)->assertJsonPath('account', ['name' => "Ada's account", 'kind' => 'setup_token', 'isYours' => false, 'ownerName' => null, 'isShared' => false, 'icon' => 'briefcase', 'color' => 'violet']);

    $thread->update(['shared_work_started_at' => now()]);
    ($this->environment)($thread)->assertJsonPath('account.ownerName', 'Ada Lovelace')->assertJsonPath('account.isShared', true);

    $account->update(['owner_user_id' => null]);
    ($this->environment)($thread)->assertJsonPath('account.ownerName', null)->assertJsonPath('account.name', 'Ada private label')->assertJsonPath('account.isYours', false);
});

it('offers context only for a repository with changes and no open pull request', function () {
    $thread = Thread::factory()->create(['repo' => 'acme/app']);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'pr_url' => 'https://github.com/acme/open/pull/9']);
    $add = fn (string $repo, array $attributes = [], string $state = 'changes') => ThreadRepository::factory()->{$state}()->create(['thread_id' => $thread->id, 'repo' => $repo, ...$attributes]);
    $add('acme/web', ['added_by' => 'claude', 'sandbox_path' => '/home/yak/extras/web', 'setup_status' => 'failed', 'setup_error' => 'npm ci failed', 'setup_output' => 'log']);
    $add('acme/open', ['pull_request_url' => $task->pr_url]);
    $add('acme/docs', [], 'context');

    ($this->environment)($thread)
        ->assertJsonPath('repositories.0.path', '/home/yak/extras/web')
        ->assertJsonPath('repositories.0.setupStatus', 'failed')
        ->assertJsonPath('repositories.0.setupError', 'npm ci failed')
        ->assertJsonPath('repositories.0.setupOutput', 'log')
        ->assertJsonPath('repositories.0.addedBy', 'claude')
        ->assertJsonPath('repositories.0.isDatasetAttached', false)
        ->assertJsonPath('repositories.0.canMakeContextOnly', true)
        ->assertJsonPath('repositories.1.canMakeContextOnly', false)
        ->assertJsonPath('repositories.2.role', 'context')
        ->assertJsonPath('repositories.2.canMakeContextOnly', false);
});

it('lists the directories the latest teleport did not upload', function () {
    $thread = Thread::factory()->create();
    Teleport::factory()->create(['thread_id' => $thread->id, 'payload' => ['missing_directories' => ['/Users/ada/old']]]);
    $latest = Teleport::factory()->create(['thread_id' => $thread->id, 'payload' => ['missing_directories' => ['/Users/ada/shared', 7, '/Users/ada/data']]]);

    ($this->environment)($thread)->assertJsonPath('notUploadedDirectories', ['/Users/ada/shared', '/Users/ada/data']);

    $latest->update(['payload' => ['missing_directories' => 'none']]);
    ($this->environment)($thread)->assertJsonPath('notUploadedDirectories', []);
});
