<?php

use App\DataTransferObjects\SandboxWake;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Events\TurnFailed;
use App\Jobs\Threads\ResumeWaitingTurnJob;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadTurnMessage;
use App\Services\ClaudeAccounts\AccountConcurrency;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadTurns;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

/** @param array<string, mixed> $attributes */
function threadTurnsWaitingRun(TurnState $state, string $prompt = 'go', array $attributes = []): TaskRun
{
    [$thread, $task, $account] = threadWithTask();

    return TaskRun::factory()->create([
        'yak_task_id' => $task->id, 'thread_id' => $thread->id, 'claude_account_id' => $account->id,
        'turn_state' => $state, 'prompt_uuid' => (string) Str::uuid(), 'prompt' => $prompt, 'finished_at' => null, ...$attributes,
    ]);
}

/** A waiting turn that holds the thread lock and blocks the thread, with its prompt message. */
function threadTurnsLockedWaitingRun(TurnState $state = TurnState::WaitingForAccount): TaskRun
{
    $run = threadTurnsWaitingRun($state);
    $run->thread->forceFill([
        'lock_holder' => ThreadLockHolder::Sandbox, 'lock_turn_id' => (string) $run->id,
        'blocked_reason' => ThreadBlockReason::WaitingForAccount, 'blocked_at' => now(),
    ])->save();
    ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) $run->prompt_uuid, 'kind' => TurnMessageKind::Prompt, 'state' => TurnMessageState::Sent]);

    return $run;
}

function threadTurnsWithoutBaseline(): TaskRun
{
    $run = threadTurnsWaitingRun(TurnState::WaitingForAccount);
    $run->thread->forceFill(['settings_baseline' => null, 'settings_baseline_commit' => null])->save();
    Repository::factory()->create(['slug' => $run->thread->repo, 'github_full_name' => 'acme/widgets', 'default_branch' => 'main']);

    return $run;
}

function threadTurnsResumePasses(int $passes): void
{
    foreach (range(1, $passes) as $pass) {
        app(ThreadTurns::class)->resumeWaiting();
    }
}

it('starts the waiting and the old pending turns, oldest first, and leaves the others', function (): void {
    $account = threadTurnsWaitingRun(TurnState::WaitingForAccount, 'account');
    $sandbox = threadTurnsWaitingRun(TurnState::WaitingForSandbox, 'sandbox');
    $sandbox->thread->forceFill(['blocked_reason' => ThreadBlockReason::WaitingForSandbox])->save();
    $pending = threadTurnsWaitingRun(TurnState::Pending, 'pending', ['started_at' => now()->subMinute()]);
    $blocked = threadTurnsWaitingRun(TurnState::Pending, 'blocked', ['started_at' => now()->subMinute()]);
    $blocked->thread->forceFill(['blocked_reason' => ThreadBlockReason::UsageLimit])->save();
    $fresh = threadTurnsWaitingRun(TurnState::Pending, 'fresh', ['started_at' => now()]);
    $fakes = fakeTurnCollaborators();
    $slots = [];
    $fakes['concurrency']->shouldReceive('acquire')->andReturnUsing(function ($acquiring, TaskRun $run) use (&$slots): bool {
        $slots[] = $run->prompt;

        return true;
    });
    $sent = [];
    $fakes['commands']->shouldReceive('startRunner');
    $fakes['commands']->shouldReceive('turn')->andReturnUsing(function (Thread $thread, string $uuid, string $text) use (&$sent): void {
        $sent[] = $text;
    });

    app(ThreadTurns::class)->resumeWaiting();

    expect($sent)->toBe(['account', 'sandbox', 'pending'])
        // A turn that waits for its sandbox has its slot already.
        ->and($slots)->toBe(['account', 'pending'])
        ->and($account->refresh()->turn_state)->toBe(TurnState::Running)
        ->and($sandbox->refresh()->turn_state)->toBe(TurnState::Running)
        ->and($sandbox->thread->refresh()->blocked_reason)->toBeNull()
        ->and($pending->refresh()->turn_state)->toBe(TurnState::Running)
        ->and($blocked->refresh()->turn_state)->toBe(TurnState::Pending)
        ->and($fresh->refresh()->turn_state)->toBe(TurnState::Pending);
});

it('never wakes a sandbox in the driver, which reads the output of every thread', function (): void {
    $run = threadTurnsWaitingRun(TurnState::WaitingForSandbox);
    fakeTurnCollaborators()['sandbox']->shouldNotReceive('ensureAwake');
    Queue::fake([ResumeWaitingTurnJob::class]);

    app(ThreadDriver::class)->tick();
    app(ThreadDriver::class)->tick();

    Queue::assertPushedTimes(ResumeWaitingTurnJob::class, 1);
    Queue::assertPushedOn('yak-interactive', ResumeWaitingTurnJob::class, fn (ResumeWaitingTurnJob $job): bool => $job->taskRunId === $run->id);
});

it('leaves a turn alone that ended or waits for a Retry before its job ran', function (): void {
    fakeTurnCollaborators()['sandbox']->shouldNotReceive('ensureAwake');

    foreach (['stopped' => [TurnState::Interrupted, null], 'waits for a Retry' => [TurnState::Pending, ThreadBlockReason::RestoreFailed]] as $case => [$state, $reason]) {
        $run = threadTurnsWaitingRun($state, attributes: ['started_at' => now()->subMinute()]);
        $run->thread->forceFill(['blocked_reason' => $reason])->save();

        (new ResumeWaitingTurnJob($run->id))->handle(app(ThreadTurns::class));

        expect($run->refresh()->turn_state)->toBe($state, $case);
    }
});

it('keeps waiting without a slot, then moves on to the sandbox wait while it restores', function (): void {
    $run = threadTurnsWaitingRun(TurnState::WaitingForAccount);
    fakeTurnCollaborators(slotFree: false)['commands']->shouldNotReceive('turn');

    app(ThreadTurns::class)->resumeWaiting();

    expect($run->refresh()->turn_state)->toBe(TurnState::WaitingForAccount);

    fakeTurnCollaborators(wake: SandboxWake::restoring())['commands']->shouldNotReceive('turn');

    app(ThreadTurns::class)->resumeWaiting();

    expect($run->refresh()->turn_state)->toBe(TurnState::WaitingForSandbox);
});

it('holds a turn back from a half-built sandbox until the failed restore is retried', function (): void {
    $run = threadTurnsWaitingRun(TurnState::WaitingForAccount);
    $isRestored = false;
    $fakes = fakeTurnCollaborators();
    $fakes['concurrency']->shouldReceive('acquire')->twice()->andReturnUsing(fn ($account, TaskRun $acquiring): bool => $acquiring->forceFill(['account_slot_held_at' => now()])->save());
    $fakes['concurrency']->shouldReceive('releaseRun')->once();
    $fakes['sandbox']->shouldReceive('ensureAwake')->andReturnUsing(function (Thread $thread) use (&$isRestored): SandboxWake {
        if ($isRestored) {
            return SandboxWake::ready();
        }

        $thread->update(['blocked_reason' => ThreadBlockReason::RestoreFailed, 'blocked_at' => now(), 'sandbox_state' => ThreadSandboxState::Running]);

        return new SandboxWake(false, false, false);
    });
    $fakes['commands']->shouldReceive('startRunner')->once();
    $fakes['commands']->shouldReceive('turn')->once();

    app(ThreadTurns::class)->resumeWaiting();
    $this->travel(1)->minutes();
    app(ThreadTurns::class)->resumeWaiting();

    expect($run->refresh()->turn_state)->toBe(TurnState::Pending)
        ->and($run->thread->refresh()->blocked_reason)->toBe(ThreadBlockReason::RestoreFailed);

    $isRestored = true;
    $run->thread->update(['blocked_reason' => null, 'blocked_at' => null]);
    app(ThreadTurns::class)->resumeWaiting();

    expect($run->refresh()->turn_state)->toBe(TurnState::Running);
});

it('fails a waiter through the turn finisher, frees the thread and lets a new turn start', function (): void {
    Event::fake([TurnFailed::class]);
    $run = threadTurnsLockedWaitingRun();
    $commands = fakeTurnCollaborators()['commands'];
    $commands->shouldReceive('startRunner');
    $commands->shouldReceive('turn')->once();

    app(ThreadTurns::class)->failWaiter($run);

    $thread = $run->thread->refresh();
    expect($run->refresh()->turn_state)->toBe(TurnState::Failed)
        ->and($thread->lock_holder)->toBe(ThreadLockHolder::None)
        ->and($thread->lock_turn_id)->toBeNull()
        ->and($thread->blocked_reason)->toBeNull()
        ->and(ThreadTurnMessage::query()->where('task_run_id', $run->id)->value('state'))->toBe(TurnMessageState::Cancelled);
    Event::assertDispatched(TurnFailed::class);

    expect(app(ThreadTurns::class)->start($run->task, 'again', null, null)->turn_state)->toBe(TurnState::Running);
});

it('frees the slot and the lock of a failed waiter, also on a closed thread', function (): void {
    $run = threadTurnsLockedWaitingRun(TurnState::WaitingForSandbox);
    $run->forceFill(['account_slot_held_at' => now()])->save();
    $run->thread->forceFill(['status' => ThreadStatus::Closed])->save();
    $concurrency = app(AccountConcurrency::class);

    expect($concurrency->heldCount($run->claudeAccount))->toBe(1);

    app(ThreadTurns::class)->failWaiter($run);

    expect($concurrency->heldCount($run->claudeAccount))->toBe(0)
        ->and($run->refresh()->turn_state)->toBe(TurnState::Failed)
        ->and($run->thread->refresh()->lock_holder)->toBe(ThreadLockHolder::None);
});

it('fails a waiter whose thread is gone without an event and frees its slot', function (): void {
    Event::fake([TurnFailed::class]);
    $run = threadTurnsLockedWaitingRun(TurnState::WaitingForSandbox);
    $run->forceFill(['account_slot_held_at' => now()])->save();
    Schema::disableForeignKeyConstraints();
    $run->thread->delete();
    Schema::enableForeignKeyConstraints();
    $run->forceFill(['thread_id' => $run->thread_id])->refresh();

    app(ThreadTurns::class)->failWaiter($run);

    expect($run->refresh()->turn_state)->toBe(TurnState::Failed)
        ->and($run->account_slot_held_at)->toBeNull();
    Event::assertNotDispatched(TurnFailed::class);
});

it('tries a waiter that throws again and fails it on the fifth pass, without blaming the settings', function (): void {
    $run = threadTurnsWaitingRun(TurnState::WaitingForAccount);
    $run->thread->forceFill(['settings_baseline' => null, 'settings_baseline_commit' => null])->save();
    fakeTurnCollaborators()['sandbox']->shouldReceive('ensureAwake')->andThrow(new RuntimeException('The sandbox did not start.'));

    foreach (range(1, 4) as $pass) {
        app(ThreadTurns::class)->resumeWaiting();

        expect($run->refresh()->turn_state)->toBe(TurnState::WaitingForAccount, "pass {$pass}");
    }

    app(ThreadTurns::class)->resumeWaiting();

    expect($run->refresh()->turn_state)->toBe(TurnState::Failed)
        ->and($run->thread->refresh()->lock_holder)->toBe(ThreadLockHolder::None)
        ->and($run->thread->settings_baseline)->toBeNull()
        ->and(ThreadEvent::query()->where('thread_id', $run->thread_id)->where('type', 'auto_mode.off')->exists())->toBeFalse();
});

it('forgets the failures of a waiter that advances, and keeps them while another worker starts it', function (): void {
    $advancing = threadTurnsWaitingRun(TurnState::WaitingForAccount);
    $busy = threadTurnsWaitingRun(TurnState::WaitingForSandbox);
    Cache::put("thread-turns:advance-failures:{$advancing->id}", 4, now()->addDay());
    Cache::put("thread-turns:advance-failures:{$busy->id}", 4, now()->addDay());
    Cache::lock("thread-turns:advance:{$busy->id}", 60)->get();
    fakeTurnCollaborators(slotFree: false)['sandbox']->shouldNotReceive('ensureAwake');

    app(ThreadTurns::class)->resume($advancing->id);
    app(ThreadTurns::class)->resume($busy->id);

    expect(Cache::has("thread-turns:advance-failures:{$advancing->id}"))->toBeFalse()
        ->and($advancing->refresh()->turn_state)->toBe(TurnState::WaitingForAccount)
        ->and(Cache::get("thread-turns:advance-failures:{$busy->id}"))->toBe(4);
});

it('fails a waiter at once when its account is gone and starts the next one in the same pass', function (): void {
    $first = threadTurnsWaitingRun(TurnState::WaitingForAccount, 'first');
    $second = threadTurnsWaitingRun(TurnState::WaitingForAccount, 'second');
    $fakes = fakeTurnCollaborators();
    $fakes['concurrency']->shouldReceive('releaseRun');
    $fakes['concurrency']->shouldReceive('acquire')->andReturnUsing(fn ($account, TaskRun $run): bool => $run->id === $first->id ? throw new ModelNotFoundException : true);
    $fakes['commands']->shouldReceive('startRunner');
    $fakes['commands']->shouldReceive('turn')->once();

    app(ThreadTurns::class)->resumeWaiting();

    expect($first->refresh()->turn_state)->toBe(TurnState::Failed)
        ->and($second->refresh()->turn_state)->toBe(TurnState::Running);
});

it('fetches a missing settings baseline from GitHub before the turn starts', function (): void {
    $run = threadTurnsWithoutBaseline();
    $run->thread->forceFill(['runner_started_at' => now()->subDay()])->save();
    configureFakeGitHubApp();
    Http::fake([...gitHubTokenFake(),
        'api.github.com/repos/acme/widgets/branches/main' => Http::response(['commit' => ['sha' => str_repeat('d', 40)]]),
        'api.github.com/repos/acme/widgets/contents/.claude/settings.json*' => Http::response('{"permissions":{"allow":["Read"]}}'),
        'api.github.com/repos/acme/widgets/git/trees/*' => Http::response(['tree' => []]),
    ]);
    $commands = fakeTurnCollaborators()['commands'];
    $atStart = null;
    $commands->shouldReceive('startRunner')->once()->andReturnUsing(function (Thread $thread) use (&$atStart): void {
        $atStart = $thread->fresh()->settings_baseline;
    });
    $commands->shouldIgnoreMissing();

    app(ThreadTurns::class)->resumeWaiting();

    expect($atStart)->toBe(['project' => hash('sha256', '{"permissions":{"allow":["Read"]}}')])
        ->and($run->thread->fresh()->settings_baseline_commit)->toBe(str_repeat('d', 40));
});

it('fails the turn with a visible reason when GitHub does not give the settings baseline', function (): void {
    $run = threadTurnsWithoutBaseline();
    configureFakeGitHubApp();
    Http::fake([...gitHubTokenFake(), 'api.github.com/*' => Http::response(['message' => 'Server Error'], 502)]);
    fakeTurnCollaborators()['commands']->shouldNotReceive('startRunner');

    threadTurnsResumePasses(5);

    expect($run->refresh()->turn_state)->toBe(TurnState::Failed)
        ->and($run->thread->fresh()->settings_baseline)->toBeNull()
        ->and(ThreadEvent::query()->where('thread_id', $run->thread_id)->where('type', 'auto_mode.off')->sole()->payload)
        ->toBe(['cause' => 'the settings could not be read from GitHub', 'setting' => null, 'blocked' => true]);
});

it('ends a waiting turn instead of sending it once the repository of its thread became public', function (): void {
    $run = threadTurnsWaitingRun(TurnState::WaitingForAccount);
    Repository::factory()->public()->create(['slug' => $run->thread->repo]);
    $commands = fakeTurnCollaborators()['commands'];
    $commands->shouldReceive('startRunner', 'turn')->never();

    app(ThreadTurns::class)->resume($run->id);

    expect($run->refresh()->turn_state)->toBe(TurnState::Interrupted);
});
