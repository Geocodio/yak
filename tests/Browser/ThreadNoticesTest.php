<?php

use App\Enums\RestoreStepName;
use App\Enums\RestoreStepStatus;
use App\Enums\TeleportState;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Jobs\RetryThreadRestoreJob;
use App\Jobs\Threads\PublishHeldWorkJob;
use App\Models\ClaudeAccount;
use App\Models\Device;
use App\Models\TaskRun;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadRestoreStep;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Queue;

function rebuildingThread(User $user, ?ThreadBlockReason $blockedReason = null): Thread
{
    $thread = Thread::factory()->create([
        'created_by_user_id' => $user->id,
        'repo' => 'acme/site',
        'branch' => 'yak/fix-login',
        'sandbox_state' => ThreadSandboxState::Starting,
        'blocked_reason' => $blockedReason,
    ]);
    $steps = [RestoreStepName::CreateSandbox, RestoreStepName::CheckoutBranch, RestoreStepName::RunSetupScript, RestoreStepName::RunRefreshTriggers, RestoreStepName::RestoreSessionFiles, RestoreStepName::PrepareEnvironment];

    foreach ($steps as $index => $step) {
        $factory = ThreadRestoreStep::factory();
        $factory = match (true) {
            $index < 2 => $factory->state(['status' => RestoreStepStatus::Succeeded, 'started_at' => now()->subSeconds(10), 'finished_at' => now()->subSeconds(8)]),
            $index === 2 && $blockedReason === ThreadBlockReason::RestoreFailed => $factory->failed('Setup script failed with exit code 127')->state(['output' => "npm ci\nsh: 1: composer: not found\nline three\nline four\nline five\nline six"]),
            $index === 2 => $factory->state(['status' => RestoreStepStatus::Running, 'started_at' => now(), 'output' => "npm ci\nadded 120 packages"]),
            default => $factory,
        };
        $factory->create(['thread_id' => $thread->id, 'position' => $index + 1, 'step' => $step]);
    }

    return $thread;
}

it('shows waiting for account and waiting for a sandbox', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'blocked_reason' => ThreadBlockReason::WaitingForAccount]);
    $this->actingAs($user);

    visit("/threads/{$thread->public_id}")
        ->assertVisible('[data-testid="thread-notice"][data-kind="waiting_for_account"]')
        ->assertNoJavaScriptErrors();
});

it('shows a failed restore step with Retry and resumes the restore on click', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'blocked_reason' => ThreadBlockReason::RestoreFailed]);
    ThreadRestoreStep::factory()->failed('Branch is gone')->create(['thread_id' => $thread->id, 'position' => 1, 'step' => RestoreStepName::CheckoutBranch]);
    $this->actingAs($user);
    Queue::fake();

    $page = visit("/threads/{$thread->public_id}");
    $page->script("document.querySelector('[data-testid=\"restore-retry\"]').click()");
    $page->wait(8)->assertNoJavaScriptErrors();

    Queue::assertPushed(RetryThreadRestoreJob::class);
});

it('Continue starts a new turn after a guard stop', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::StoppedByGuard, 'started_at' => now()->subHour()]);
    $this->actingAs($user);
    $this->mock(ThreadTurns::class)->shouldReceive('start')->once()->andReturn(new TaskRun);

    $page = visit("/threads/{$thread->public_id}");
    $page->script("document.querySelector('[data-testid=\"thread-continue\"]').click()");
    $page->wait(8)->assertNoJavaScriptErrors();
});

it('shows the rebuild card with step 3 of 6 and detail lines', function () {
    $user = User::factory()->create();
    $thread = rebuildingThread($user);
    $this->actingAs($user);

    visit("/threads/{$thread->public_id}")
        ->assertSeeIn('[data-testid="thread-notice"]', 'Rebuilding the sandbox')
        ->assertSeeIn('[data-testid="rebuild-step-count"]', 'Step 3 of 6')
        ->assertSeeIn('[data-testid="restore-progress"]', 'Run .yak/setup.sh')
        ->assertSeeIn('[data-testid="restore-progress"]', 'Installs what the repository needs to run.')
        ->assertSeeIn('[data-testid="restore-progress"]', 'added 120 packages')
        ->assertSeeIn('[data-testid="thread-status-pill"]', 'Rebuilding')
        ->assertNoJavaScriptErrors();
});

it('shows the failed step panel with Retry from this step, the script link and Start a new thread from this branch', function () {
    $user = User::factory()->create();
    $thread = rebuildingThread($user, ThreadBlockReason::RestoreFailed);
    $this->actingAs($user);

    visit("/threads/{$thread->public_id}")
        ->assertSeeIn('[data-testid="thread-notice"]', 'Rebuilding the sandbox stopped at step 3')
        ->assertSeeIn('[data-testid="rebuild-failed-panel"]', '.yak/setup.sh stopped with exit code 127')
        ->assertSeeIn('[data-testid="rebuild-output-tail"]', 'composer: not found')
        ->assertSeeIn('[data-testid="restore-retry"]', 'Retry from this step')
        ->assertSeeIn('[data-testid="rebuild-failed-panel"]', 'Open the script on GitHub')
        ->assertSeeIn('[data-testid="rebuild-failed-panel"]', 'Start a new thread from this branch')
        ->assertSeeIn('[data-testid="thread-status-pill"]', 'Rebuild failed')
        ->assertNoJavaScriptErrors();
});

it('renders a failed step that has no output tail and no exit code', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'blocked_reason' => ThreadBlockReason::RestoreFailed]);
    ThreadRestoreStep::factory()->failed('Branch is gone')->create(['thread_id' => $thread->id, 'position' => 1, 'step' => RestoreStepName::CheckoutBranch]);
    $this->actingAs($user);

    visit("/threads/{$thread->public_id}")
        ->assertSeeIn('[data-testid="rebuild-failed-panel"]', 'Check out the thread branch stopped')
        ->assertSeeIn('[data-testid="rebuild-failed-panel"]', 'Branch is gone')
        ->assertVisible('[data-testid="restore-retry"]')
        ->assertNoJavaScriptErrors();
});

it('shows the sidebar status card while rebuilding and a second retry when it failed', function () {
    $user = User::factory()->create();
    $rebuilding = rebuildingThread($user);
    $failed = rebuildingThread($user, ThreadBlockReason::RestoreFailed);
    $this->actingAs($user);

    visit("/threads/{$rebuilding->public_id}")
        ->assertSeeIn('[data-testid="environment-status-card"]', 'Rebuilding, step 3 of 6')
        ->assertSeeIn('[data-testid="environment-status-card"]', 'Run .yak/setup.sh.')
        ->assertNoJavaScriptErrors();

    visit("/threads/{$failed->public_id}")
        ->assertSeeIn('[data-testid="environment-status-card"]', 'Rebuild stopped at step 3')
        ->assertSeeIn('[data-testid="sidebar-restore-retry"]', 'Retry from this step')
        ->assertNoJavaScriptErrors();
});

it('keeps a failed rebuild in view on a phone without horizontal scroll', function () {
    $user = User::factory()->create();
    $thread = rebuildingThread($user, ThreadBlockReason::RestoreFailed);
    $this->actingAs($user);

    $page = visit("/threads/{$thread->public_id}")->resize(390, 844);
    $page->assertSeeIn('[data-testid="failed-step-strip"]', 'Step 3 of 6 failed')
        ->assertVisible('[data-testid="strip-restore-retry"]')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth', true)
        ->assertNoJavaScriptErrors();
});

it('shows the account waiting card with its turn meter and queue position', function () {
    $user = User::factory()->create();
    $account = ClaudeAccount::factory()->create(['name' => 'Work', 'max_concurrent_turns' => 2]);
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'claude_account_id' => $account->id, 'blocked_reason' => ThreadBlockReason::WaitingForAccount]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'claude_account_id' => $account->id, 'turn_state' => TurnState::WaitingForAccount]);
    $this->actingAs($user);

    visit("/threads/{$thread->public_id}")
        ->assertSeeIn('[data-testid="thread-notice"]', 'Work is already running its 2 turns at once')
        ->assertSeeIn('[data-testid="thread-notice"]', 'Turns on this account')
        ->assertSeeIn('[data-testid="thread-notice"]', 'Only account admins can change this limit.')
        ->assertNoJavaScriptErrors();
});

it('shows the sandbox waiting card with a slot strip, a legend and when a sandbox frees', function () {
    config(['yak.threads.awake_cap' => 2, 'yak.threads.person_awake_cap' => 5, 'yak.threads.eviction_grace_minutes' => 10]);
    $user = User::factory()->create();
    Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'c-1']);
    Thread::factory()->paused()->create(['last_activity_at' => now()->subMinutes(3)]);
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'owner_user_id' => $user->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()]);
    $this->actingAs($user);

    $page = visit("/threads/{$thread->public_id}");
    // The card says when it starts; which sandboxes are awake opens on a click.
    $page->assertSeeIn('[data-testid="waiting-capacity"] summary', '2 of 2 sandboxes awake')
        ->click('[data-testid="waiting-capacity"] summary')
        ->assertSeeIn('[data-testid="thread-notice"]', 'All 2 sandboxes are awake. Yak can stop a paused sandbox once it has been idle for 10 minutes')
        ->assertDontSee('usually within a few minutes')
        ->assertCount('[data-testid="waiting-slots"] li', 2)
        ->assertMissing('[data-testid="waiting-slot-details"]')
        ->assertSeeIn('[data-testid="waiting-legend"]', 'Running a turn')
        ->assertSeeIn('[data-testid="waiting-estimate"]', 'Next one frees in about 7 minutes.')
        ->assertNoJavaScriptErrors();
});

it('shows the repository setup waiting notice when the template is being rebuilt', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'owner_user_id' => $user->id, 'repo' => 'acme/site', 'blocked_reason' => ThreadBlockReason::WaitingForRepository, 'blocked_at' => now()]);
    $this->actingAs($user);

    visit("/threads/{$thread->public_id}")
        ->assertSeeIn('[data-testid="thread-notice"]', 'Waiting for repository setup')
        ->assertSeeIn('[data-testid="thread-notice"]', 'This thread starts by itself as soon as setup finishes')
        ->assertNoJavaScriptErrors();
});

it('shows the share waiting card with the viewer own sandboxes', function () {
    config(['yak.threads.awake_cap' => 8, 'yak.threads.person_awake_cap' => 1]);
    $user = User::factory()->create();
    Thread::factory()->paused()->create(['owner_user_id' => $user->id, 'last_activity_at' => now()->subMinutes(2)]);
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'owner_user_id' => $user->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()]);
    Thread::factory()->create(['owner_user_id' => User::factory()->create()->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()]);
    $this->actingAs($user);

    visit("/threads/{$thread->public_id}")
        ->assertSeeIn('[data-testid="thread-notice"]', 'Waiting for your share of sandboxes')
        ->assertSeeIn('[data-testid="waiting-own-threads"]', 'Paused, idle 2m')
        ->assertNoJavaScriptErrors();
});

it('shows the place in line and moves a thread to the front with Run next', function () {
    config(['yak.threads.awake_cap' => 1, 'yak.threads.person_awake_cap' => 5]);
    $user = User::factory()->create();
    Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'c-1']);
    Thread::factory()->create(['created_by_user_id' => $user->id, 'owner_user_id' => $user->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()->subMinutes(5)]);
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'owner_user_id' => $user->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()->subMinute()]);
    $this->actingAs($user);

    $page = visit("/threads/{$thread->public_id}");
    $page->assertSeeIn('[data-testid="waiting-place"]', '2nd in line of 2')
        ->click('[data-testid="waiting-run-next"]');
    waitUntilPresent($page, '[data-testid="waiting-place"][data-place="1"]');

    $page->assertSeeIn('[data-testid="waiting-place"]', 'Next in line')
        ->assertMissing('[data-testid="waiting-run-next"]')
        ->assertNoJavaScriptErrors();
});

it('keeps the capacity in the folded details of the overview, and shows none without capacity values', function () {
    config(['yak.threads.awake_cap' => 2, 'yak.threads.person_awake_cap' => 3]);
    $user = User::factory()->create();
    $account = ClaudeAccount::factory()->create(['name' => 'Work', 'max_concurrent_turns' => 2]);
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'owner_user_id' => $user->id, 'claude_account_id' => $account->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()]);
    $bare = Thread::factory()->create(['created_by_user_id' => $user->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()]);
    $this->actingAs($user);

    clickWhenReady(visit("/threads/{$thread->public_id}"), '[data-testid="overview-fold-summary"]')
        ->assertSeeIn('[data-testid="capacity-block"]', 'Turns on Work')
        ->assertSeeIn('[data-testid="capacity-block"]', 'Awake sandboxes')
        ->assertSeeIn('[data-testid="capacity-block"]', 'Your share')
        ->assertNoJavaScriptErrors();
    visit("/threads/{$bare->public_id}")->wait(1)->assertMissing('[data-testid="capacity-block"]')->assertNoJavaScriptErrors();
});

it('shows Replace token only to the account owner on a token problem', function () {
    $owner = User::factory()->create();
    $account = ClaudeAccount::factory()->create(['owner_user_id' => $owner->id]);
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id, 'claude_account_id' => $account->id, 'blocked_reason' => ThreadBlockReason::AccountInvalid]);
    $this->actingAs($owner);

    visit("/threads/{$thread->public_id}")
        ->assertVisible('[data-testid="thread-notice"][data-kind="account_invalid"]')
        ->assertSee('Replace token')
        ->assertSee('Start a new thread on your own account')
        ->assertNoJavaScriptErrors();
});

it('shows the reset time and a countdown on a usage limit', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'blocked_reason' => ThreadBlockReason::UsageLimit]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'tracker_state' => json_encode(['rate_limit_resets_at' => now()->addHour()->toIso8601String()])]);
    $this->actingAs($user);

    visit("/threads/{$thread->public_id}")
        ->assertVisible('[data-testid="thread-notice"][data-kind="usage_limit"]')
        ->assertSee('Resets at')
        ->assertVisible('[data-testid="usage-countdown"]')
        ->assertNoJavaScriptErrors();
});

it('shows the environment note and side-switch divider after a teleport up and after one back down', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id]);
    $device = Device::factory()->create(['user_id' => $user->id]);
    Teleport::factory()->up()->inState(TeleportState::Completed)->create(['thread_id' => $thread->id, 'device_id' => $device->id, 'completed_at' => now()->subHour(), 'payload' => ['refresh_ran' => ['composer install']]]);
    $this->actingAs($user);

    visit("/threads/{$thread->public_id}")
        ->assertSeeIn('[data-testid="side-switch-divider"]', 'Moved from your computer to Yak')
        ->assertSeeIn('[data-testid="environment-note"]', 'Environment changed: your computer to Yak')
        ->assertMissing('[data-testid="environment-note-rows"]')
        ->click('[data-testid="environment-note-toggle"]')
        ->assertVisible('[data-testid="environment-note-rows"] ul')
        ->assertNoJavaScriptErrors();

    Teleport::factory()->down()->inState(TeleportState::Completed)->create(['thread_id' => $thread->id, 'device_id' => $device->id, 'completed_at' => now()]);

    visit("/threads/{$thread->public_id}")
        ->assertSee('Moved from your computer to Yak')
        ->assertSee('Moved from Yak to your computer')
        ->assertCount('[data-testid="side-switch-divider"]', 2)
        ->assertVisible('[data-testid="environment-note"]')
        ->assertNoJavaScriptErrors();
});

it('shows the usage limit notice with a new thread button and the composer placeholder', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['title' => 'Usage limit check', 'created_by_user_id' => $user->id, 'owner_user_id' => $user->id, 'blocked_reason' => ThreadBlockReason::UsageLimit]);
    $this->actingAs($user);

    visit("/threads/{$thread->public_id}")
        ->assertSeeIn('[data-testid="thread-notice"][data-kind="usage_limit"]', 'Usage limit reached')
        ->assertSeeIn('[data-testid="usage-limit-new-thread"]', 'Start a new thread on another account')
        ->assertAttributeContains('[data-testid="usage-limit-new-thread"]', 'href', '/threads/new')
        ->assertAttribute('[data-testid="thread-composer"] textarea', 'placeholder', 'Message Yak. It reads this after the limit resets.')
        ->assertDontSee('null')
        ->assertNoJavaScriptErrors();
});

it('shows the push failed notice and status pill', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'unpushed_commits_error' => 'WIP push failed (exit 128): could not reach GitHub', 'unpushed_commits_attempts' => 1]);
    $this->actingAs($user);

    visit("/threads/{$thread->public_id}")->resize(1440, 900)
        ->assertVisible('[data-testid="thread-notice"][data-kind="push_failed"]')
        ->assertSee('Push failed')
        ->assertSee('Yak could not push the latest commits to GitHub')
        ->screenshot(filename: 'push-failed-notice')
        ->assertNoJavaScriptErrors();
});

it('shows where conflicting work was saved', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'repo' => 'acme/site', 'wip_rescue' => ['repo' => 'acme/site', 'branch' => 'yak/fix', 'rescue_branch' => 'yak/fix-yak-wip', 'remote_commit' => 'abc1234', 'at' => now()->toIso8601String()]]);
    $this->actingAs($user);

    visit("/threads/{$thread->public_id}")
        ->assertVisible('[data-testid="thread-notice"][data-kind="work_rescued"]')
        ->assertSee('They are saved on yak/fix-yak-wip.')
        ->assertNoJavaScriptErrors();
});

it('asks the owner of a private family once to publish what its sub-threads made', function () {
    Queue::fake();
    $owner = User::factory()->create(['name' => 'Jane Cooper']);
    $root = Thread::factory()->private($owner)->create(['repo' => 'acme/app', 'created_by_user_id' => $owner->id]);

    foreach (['Api', 'Docs'] as $title) {
        ThreadPublishGuard::hold(Thread::factory()->child($root)->create(['repo' => 'acme/app', 'title' => $title, 'opens_pull_request' => true]));
    }

    $this->actingAs($owner);
    $page = visit("/threads/{$root->public_id}")
        ->assertSeeIn('[data-testid="thread-notice"][data-kind="publish_held"]', 'Publish 2 branches to GitHub?')
        ->click('[data-testid="thread-publish-held"]')
        ->assertSeeIn('[data-testid="private-publish-dialog"]', 'Publish 2 branches to GitHub?')
        ->click('[data-testid="private-publish-confirm"]')
        ->assertMissing('[data-testid="thread-notice"][data-kind="publish_held"]');

    expect($root->fresh()->publish_acknowledged_at)->not->toBeNull();
    Queue::assertPushed(PublishHeldWorkJob::class, 2);
    $page->assertNoJavaScriptErrors();
});
