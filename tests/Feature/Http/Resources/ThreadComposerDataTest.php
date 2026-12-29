<?php

use App\Enums\ThreadBlockReason;
use App\Enums\ThreadOwnerSide;
use App\Enums\TurnState;
use App\Http\Resources\ThreadComposerData;
use App\Models\ClaudeAccount;
use App\Models\TaskAttachment;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadSession;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;

it('is idle on an open thread without a turn', function (): void {
    $account = ClaudeAccount::factory()->system()->create(['name' => 'Work']);
    $thread = Thread::factory()->create(['model' => 'opus', 'claude_account_id' => $account->id]);

    $composer = ThreadComposerData::for($thread, User::factory()->create());
    unset($composer['contextWindows']);

    expect($composer)->toBe([
        'state' => 'idle',
        'model' => 'opus',
        'effort' => null,
        'models' => app(ClaudeModelCatalog::class)->families(),
        'accountName' => 'Work',
        'nextAttachmentNumber' => 1,
        'context' => null,
        'autoCompact' => null,
        'turn' => null,
        'conflicts' => null,
        'savingSince' => null,
        'draft' => '',
    ]);
});

it('measures the active session against the window of each model and family', function (): void {
    // The shipped windows.
    expect(ThreadComposerData::for(Thread::factory()->create(), null)['contextWindows'])
        ->toMatchArray(['default' => 200_000, 'claude-sonnet-5-6' => 1_000_000, 'sonnet' => 1_000_000, 'opus' => 1_000_000]);

    config(['claude-accounts.default_context_window' => 123_000, 'claude-accounts.context_windows' => ['claude-sonnet-5-6' => 1_000_000]]);
    $thread = Thread::factory()->create();
    ThreadSession::factory()->create(['thread_id' => $thread->id, 'context_usage' => ['input' => 10, 'cacheRead' => 150, 'cacheCreation' => 40]]);

    $composer = ThreadComposerData::for($thread, User::factory()->create());

    expect($composer['context'])->toBe(['tokens' => 200, 'input' => 10, 'cacheRead' => 150, 'cacheCreation' => 40])
        ->and($composer['contextWindows'])->toMatchArray(['default' => 123_000, 'claude-sonnet-5-6' => 1_000_000, 'sonnet' => 1_000_000, 'opus' => 123_000, 'haiku' => 123_000]);
});

it('describes the turn that is under way', function (TurnState $state, ?string $agentStartedAt, string $startedAt, bool $isRunning): void {
    config(['yak.max_turns' => 150]);
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    TaskRun::factory()->create([
        'yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => $state, 'assistant_turns' => 7,
        'driver_user_id' => User::factory()->create()->id, 'started_at' => '2026-12-15 12:40:00', 'agent_started_at' => $agentStartedAt,
    ]);

    $composer = ThreadComposerData::for($thread, User::factory()->create());

    expect($composer['state'])->toBe('working')
        ->and($composer['turn'])->toBe(['steps' => 7, 'limit' => null, 'canAddSteps' => false, 'stepsToAdd' => 150, 'startedAt' => $startedAt, 'isRunning' => $isRunning]);
})->with([
    'running, the agent not started yet' => [TurnState::Running, null, '2026-12-15T12:40:00+00:00', true],
    'running, the clock starts with the agent' => [TurnState::Running, '2026-12-15 12:55:00', '2026-12-15T12:55:00+00:00', true],
    'waiting for an account' => [TurnState::WaitingForAccount, null, '2026-12-15T12:40:00+00:00', false],
]);

it('maps thread conditions to composer states', function (array $attributes, string $expected): void {
    $thread = Thread::factory()->create($attributes);

    expect(ThreadComposerData::for($thread, User::factory()->create())['state'])->toBe($expected);
})->with([
    'closed' => [['status' => 'closed'], 'disabled_closed'],
    'closed thread from before threads' => [['status' => 'closed', 'is_legacy' => true], 'legacy'],
    'computer owns it' => [['owner_side' => ThreadOwnerSide::Device], 'disabled_computer'],
    'invalid account' => [['blocked_reason' => ThreadBlockReason::AccountInvalid], 'disabled_blocked'],
    'expired account' => [['blocked_reason' => ThreadBlockReason::AccountExpired], 'disabled_blocked'],
    'exposed credential' => [['blocked_reason' => ThreadBlockReason::CredentialExposure], 'disabled_blocked'],
    'failed restore, so that Retry stays the only way back' => [['blocked_reason' => ThreadBlockReason::RestoreFailed], 'disabled_blocked'],
    'repository not set up yet' => [['blocked_reason' => ThreadBlockReason::WaitingForRepository], 'disabled_blocked'],
    'repository setup failed' => [['blocked_reason' => ThreadBlockReason::RepositorySetupFailed], 'disabled_blocked'],
    'repository became public' => [['blocked_reason' => ThreadBlockReason::RepositoryBecamePublic], 'disabled_blocked'],
    'usage limit keeps typing open' => [['blocked_reason' => ThreadBlockReason::UsageLimit], 'idle'],
    'waiting for an account keeps typing open' => [['blocked_reason' => ThreadBlockReason::WaitingForAccount], 'idle'],
    'waiting for a sandbox keeps typing open' => [['blocked_reason' => ThreadBlockReason::WaitingForSandbox], 'idle'],
]);

it('is readonly for someone who cannot drive the thread', function (): void {
    $thread = Thread::factory()->private()->create();

    expect(ThreadComposerData::for($thread, User::factory()->create())['state'])->toBe('readonly')
        ->and(ThreadComposerData::for($thread, null)['state'])->toBe('readonly');
});

it('numbers the next attachment after the ones of this thread', function (): void {
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    TaskAttachment::factory()->count(2)->create(['yak_task_id' => $task->id]);
    TaskAttachment::factory()->create();

    expect(ThreadComposerData::for($thread, User::factory()->create())['nextAttachmentNumber'])->toBe(3);
});
