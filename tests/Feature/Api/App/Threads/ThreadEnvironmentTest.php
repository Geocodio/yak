<?php

use App\Enums\RepositoryRole;
use App\Enums\RepositorySetupStatus;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadShareMode;
use App\Enums\TurnState;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Repos\ExtraRepositorySetup;
use App\Services\Threads\ThreadSharing;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Process;
use Tests\Support\ContractFixture;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    $this->owner = User::factory()->create(['name' => 'Test person']);
    $this->thread = privateThreadOf($this->owner, ['title' => 'Move search to the new index', 'name' => 'move-search', 'repo' => 'example/api']);
    $this->environment = fn (User $viewer) => $this->getJson(appThreadPath($this->thread, '/environment'), phoneHeadersFor($viewer));
});

it('shows the environment of a running thread without the name of another person\'s account', function () {
    $account = ClaudeAccount::factory()->create(['name' => 'Team account', 'owner_user_id' => User::factory()->create(['name' => 'Priya Nair'])->id]);
    $this->thread->update([
        'branch' => 'yak/move-search',
        'model' => 'opus',
        'claude_account_id' => $account->id,
        'sandbox_state' => ThreadSandboxState::Running,
        'sandbox_state_changed_at' => '2026-11-15 11:00:00',
    ]);
    $task = YakTask::factory()->create(['thread_id' => $this->thread->id, 'pr_url' => 'https://github.com/example/api/pull/2301', 'started_by_user_id' => $this->owner->id]);
    config(['yak.threads.pause_to_stop_minutes' => 30]);
    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'example/api', 'role' => RepositoryRole::Primary, 'sandbox_path' => '/workspace']);
    ThreadRepository::factory()->changes()->create([
        'thread_id' => $this->thread->id,
        'repo' => 'example/web',
        'sandbox_path' => '/workspace/example-web',
        'setup_status' => RepositorySetupStatus::Failed,
        'setup_error' => 'npm install exited with 1.',
        'setup_output' => 'npm ERR! missing script: build',
        'added_by' => 'Test person',
    ]);

    $response = ($this->environment)($this->owner)->assertOk();
    ContractFixture::assertMatches('app', 'thread-environment', $response->json(), ['repositories.*.id']);

    // A turn that still runs on the account the thread had before, and work that others took part in.
    $former = ClaudeAccount::factory()->create(['name' => 'Spare account', 'owner_user_id' => User::factory()->create(['name' => 'Sam Lee'])->id]);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $this->thread->id, 'turn_state' => TurnState::Running, 'claude_account_id' => $former->id]);
    $this->thread->forceFill(['shared_work_started_at' => now()])->save();

    ($this->environment)($this->owner)->assertOk()
        ->assertJsonPath('finishingAccount', ['id' => $former->id, 'name' => "Sam's account"])
        ->assertJsonPath('account.ownerName', 'Priya Nair')
        ->assertJsonPath('account.isShared', true);
});

it('never shows a secret from a setup log', function () {
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Running, 'branch' => 'yak/thread-branch']);
    $row = ThreadRepository::factory()->changes()->create(['thread_id' => $this->thread->id, 'repo' => 'example/web', 'setup_status' => RepositorySetupStatus::Pending]);
    Repository::factory()->create(['slug' => 'example/web', 'build_credentials' => ['NPM_TOKEN' => 'secret-value']]);

    foreach ([
        "@@YAK_BEGIN 0\ncloning from https://x-token:abc123@github.com/example/web.git\n@@YAK_EXIT 0 0 3\n",
        "@@YAK_INSPECT 0\n@@YAK_SETUP\n@@YAK_HEAD\naaa\n@@YAK_CONFIG\n\n@@YAK_FILES\n\n@@YAK_END\n",
        "@@YAK_BEGIN 0\nusing secret-value to log in\n@@YAK_EXIT 0 1 1\n",
    ] as $output) {
        app(SandboxManager::class)->queueExecResult(Process::result($output));
    }
    app(ExtraRepositorySetup::class)->setUp($this->thread, $row);

    $body = ($this->environment)($this->owner)->assertOk()->getContent();

    expect($body)->toContain('[redacted]')
        ->not->toContain('secret-value')
        ->not->toContain('abc123');
});

it('shows a bare thread to its owner and to a share recipient', function () {
    ($this->environment)($this->owner)->assertOk()
        ->assertJsonPath('sandbox.state', 'none')
        ->assertJsonPath('account', null)
        ->assertJsonPath('pullRequest', null)
        ->assertJsonPath('repositories', []);

    $recipient = User::factory()->create();
    app(ThreadSharing::class)->apply($this->thread, $this->owner, ThreadShareMode::People, [$recipient->id]);
    $this->thread->update(['claude_account_id' => ClaudeAccount::factory()->create(['owner_user_id' => $this->owner->id])->id]);

    ($this->environment)($recipient)->assertOk()->assertJsonPath('account.isYours', false);
});
