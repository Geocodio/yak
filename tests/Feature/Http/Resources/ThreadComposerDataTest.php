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

it('is idle on an open thread without a running turn', function () {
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

it('measures the active session against each model window', function () {
    $thread = Thread::factory()->create();
    ThreadSession::factory()->create(['thread_id' => $thread->id, 'context_usage' => ['input' => 10, 'cacheRead' => 150, 'cacheCreation' => 40]]);

    $composer = ThreadComposerData::for($thread, User::factory()->create());

    expect($composer['context'])->toBe(['tokens' => 200, 'input' => 10, 'cacheRead' => 150, 'cacheCreation' => 40])
        ->and($composer['contextWindows']['claude-sonnet-5-6'])->toBe(1_000_000)
        ->and($composer['contextWindows']['sonnet'])->toBe(1_000_000)
        ->and($composer['contextWindows']['opus'])->toBe(1_000_000)
        ->and($composer['contextWindows']['default'])->toBe(200_000);
});

it('is working while a turn runs', function () {
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running, 'started_at' => '2026-12-15 12:54:21', 'agent_started_at' => null]);

    $composer = ThreadComposerData::for($thread, User::factory()->create());

    expect($composer['state'])->toBe('working')
        ->and($composer['turn']['startedAt'] ?? null)->toBe(Carbon\Carbon::parse('2026-12-15 12:54:21')->toIso8601String())
        ->and($composer['turn']['isRunning'] ?? null)->toBeTrue();
});

it('starts the turn clock when the agent started, not when the turn was queued', function () {
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running, 'started_at' => '2026-12-15 12:40:00', 'agent_started_at' => '2026-12-15 12:55:00']);

    expect(ThreadComposerData::for($thread, User::factory()->create())['turn']['startedAt'] ?? null)->toBe(Carbon\Carbon::parse('2026-12-15 12:55:00')->toIso8601String());
});

it('is working but not running while the turn waits for an account', function () {
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::WaitingForAccount]);

    $composer = ThreadComposerData::for($thread, User::factory()->create());

    expect($composer['state'])->toBe('working')
        ->and($composer['turn']['isRunning'] ?? null)->toBeFalse();
});

it('maps thread conditions to composer states', function (array $attributes, string $expected) {
    $thread = Thread::factory()->create($attributes);

    expect(ThreadComposerData::for($thread, User::factory()->create())['state'])->toBe($expected);
})->with([
    'closed' => [['status' => 'closed'], 'disabled_closed'],
    'computer owns it' => [['owner_side' => ThreadOwnerSide::Device], 'disabled_computer'],
    'invalid account' => [['blocked_reason' => ThreadBlockReason::AccountInvalid], 'disabled_blocked'],
    'restore failed disables the composer so Retry stays the only way back' => [['blocked_reason' => ThreadBlockReason::RestoreFailed], 'disabled_blocked'],
    'usage limit keeps typing open' => [['blocked_reason' => ThreadBlockReason::UsageLimit], 'idle'],
    'waiting for a sandbox keeps typing open' => [['blocked_reason' => ThreadBlockReason::WaitingForSandbox], 'idle'],
]);

it('is readonly for someone who cannot drive the thread', function () {
    $thread = Thread::factory()->private()->create();

    expect(ThreadComposerData::for($thread, User::factory()->create())['state'])->toBe('readonly')
        ->and(ThreadComposerData::for($thread, null)['state'])->toBe('readonly');
});

it('numbers the next attachment after the existing ones', function () {
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    TaskAttachment::factory()->count(2)->create(['yak_task_id' => $task->id]);

    expect(ThreadComposerData::for($thread, User::factory()->create())['nextAttachmentNumber'])->toBe(3);
});
