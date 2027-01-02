<?php

use App\DataTransferObjects\SandboxWake;
use App\Enums\TaskRunKind;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Events\AccountSlotFreed;
use App\Models\ClaudeAccount;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\AccountConcurrency;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    $this->queue = new AccountConcurrency;
    $this->account = ClaudeAccount::factory()->create(['max_concurrent_turns' => 1]);
});

/** @return list<TaskRun> */
function accountRuns(int $count, array $attributes = []): array
{
    return TaskRun::factory()->count($count)->create($attributes)->all();
}

/** A run that waits for the account, on a thread with the given state, or with none. */
function accountWaiter(ClaudeAccount $account, ?array $thread = [], TurnState $state = TurnState::WaitingForAccount): TaskRun
{
    $thread = $thread === null ? null : Thread::factory()->create(['claude_account_id' => $account->id, 'model' => 'sonnet', ...$thread]);

    return TaskRun::factory()->create([
        'yak_task_id' => YakTask::factory()->create(['thread_id' => $thread?->id])->id,
        'thread_id' => $thread?->id, 'claude_account_id' => $account->id,
        'turn_state' => $state, 'prompt_uuid' => fake()->uuid(), 'prompt' => 'go', 'finished_at' => null,
    ]);
}

it('grants up to the limit, queues the rest in order and keeps accounts apart', function () {
    [$a, $b, $c, $d] = accountRuns(4);

    expect($this->queue->acquire($this->account, $a))->toBeTrue()
        ->and($this->queue->acquire($this->account, $b))->toBeFalse()
        ->and($this->queue->acquire($this->account, $c))->toBeFalse()
        ->and($a->fresh()->account_slot_held_at)->not->toBeNull()
        ->and($b->fresh()->turn_state)->toBe(TurnState::WaitingForAccount)
        ->and($this->queue->position($a->fresh()))->toBe(0)
        ->and($this->queue->position($b->fresh()))->toBe(1)
        ->and($this->queue->position($c->fresh()))->toBe(2)
        ->and($this->queue->acquire(ClaudeAccount::factory()->create(['max_concurrent_turns' => 1]), $d))->toBeTrue();

    $b->forceFill(['turn_state' => TurnState::Pending])->save();
    expect($this->queue->position($c->fresh()))->toBe(1);
});

it('frees a held slot once, by account or by run', function (string $method) {
    Event::fake([AccountSlotFreed::class]);
    [$a, $b] = accountRuns(2);
    $release = fn (TaskRun $run) => $method === 'release' ? $this->queue->release($this->account, $run) : $this->queue->releaseRun($run->fresh());
    $this->queue->acquire($this->account, $a);

    $release($a);
    $release($a);
    $release($b);

    Event::assertDispatchedTimes(AccountSlotFreed::class, 1);
    Event::assertDispatched(AccountSlotFreed::class, fn (AccountSlotFreed $event): bool => $event->claudeAccountId === $this->account->id);
    expect($a->fresh()->account_slot_held_at)->toBeNull()
        ->and($this->queue->acquire($this->account, $b))->toBeTrue();
})->with(['release', 'releaseRun']);

it('gives a run one slot however often it asks, and keeps the slots when the limit is lowered', function () {
    $this->account->update(['max_concurrent_turns' => 3]);
    [$a, $b, $c] = accountRuns(3);
    $this->queue->acquire($this->account, $a);
    $this->queue->acquire($this->account, $a);
    $this->queue->acquire($this->account, $b);
    expect($this->queue->heldCount($this->account))->toBe(2);

    $this->account->update(['max_concurrent_turns' => 1]);

    expect($this->queue->acquire($this->account, $c))->toBeFalse()
        ->and($a->fresh()->account_slot_held_at)->not->toBeNull()
        ->and($b->fresh()->account_slot_held_at)->not->toBeNull()
        ->and($this->queue->acquire($this->account, $a->fresh()))->toBeTrue();
});

it('allows 64 turns at once when that is the limit', function () {
    $this->account->update(['max_concurrent_turns' => 64]);
    [$last, $over] = accountRuns(2);
    $held = [...$last->getAttributes(), 'claude_account_id' => $this->account->id, 'account_slot_held_at' => now()];
    unset($held['id']);
    TaskRun::query()->insert(array_fill(0, 63, $held));

    expect($this->queue->acquire($this->account, $last))->toBeTrue()
        ->and($this->queue->acquire($this->account, $over))->toBeFalse();
});

it('lets the oldest waiter in before a newer run', function () {
    [$a, $b, $c] = accountRuns(3);
    $this->queue->acquire($this->account, $a);
    $this->queue->acquire($this->account, $b);
    $this->queue->release($this->account, $a);

    expect($this->queue->acquire($this->account, $c))->toBeFalse()
        ->and($c->fresh()->turn_state)->toBe(TurnState::WaitingForAccount)
        ->and($this->queue->acquire($this->account, $b->fresh()))->toBeTrue();
});

it('is not held up by a waiter that cannot go on, and leaves it waiting', function (array $thread) {
    $stale = accountWaiter($this->account, $thread);
    $healthy = accountWaiter($this->account);
    [$run] = accountRuns(1);

    expect($this->queue->position($stale))->toBe(0)
        ->and($this->queue->position($healthy))->toBe(1);

    $healthy->delete();

    expect($this->queue->acquire($this->account, $run))->toBeTrue()
        ->and($stale->fresh()->turn_state)->toBe(TurnState::WaitingForAccount);
})->with([
    'closed thread' => [['status' => ThreadStatus::Closed]],
    'usage limit' => [['blocked_reason' => ThreadBlockReason::UsageLimit]],
    'failed restore' => [['blocked_reason' => ThreadBlockReason::RestoreFailed]],
]);

it('queues behind waiters that can still go on', function (?array $thread) {
    $waiter = accountWaiter($this->account, $thread);
    [$run] = accountRuns(1);

    expect($this->queue->acquire($this->account, $run))->toBeFalse()
        ->and($this->queue->position($waiter))->toBe(1)
        ->and($this->queue->position($run->fresh()))->toBe(2);
})->with([
    'open thread' => [[]],
    'waits for the account' => [['blocked_reason' => ThreadBlockReason::WaitingForAccount]],
    'waits for a sandbox' => [['blocked_reason' => ThreadBlockReason::WaitingForSandbox]],
    'no thread' => [null],
]);

it('counts the turns of threads that the signed-in person cannot see', function () {
    $private = ['visibility' => 'private', 'owner_user_id' => User::factory()->create()->id];
    $holder = accountWaiter($this->account, $private, TurnState::Running);
    $this->queue->acquire($this->account, $holder);
    $waiter = accountWaiter($this->account, $private);
    [$run] = accountRuns(1);

    $this->actingAs(User::factory()->create());

    expect(Thread::query()->count())->toBe(0)
        ->and($this->queue->heldCount($this->account))->toBe(1)
        ->and($this->queue->acquire($this->account, $run))->toBeFalse()
        ->and($this->queue->position($run->fresh()))->toBe(2)
        ->and($this->queue->healthyWaiters($this->account->id)->pluck('id')->all())->toContain($waiter->id);
});

it('limits deep reviews on their own, without putting them in the queue', function () {
    $this->account->update(['max_concurrent_turns' => 16, 'max_concurrent_deep_reviews' => 1]);
    [$first, $second] = accountRuns(2, ['kind' => TaskRunKind::ReviewDeep]);
    [$fastReview] = accountRuns(1, ['kind' => TaskRunKind::Review]);

    expect($this->queue->acquire($this->account, $first))->toBeTrue()
        ->and($this->queue->acquire($this->account, $second))->toBeFalse()
        ->and($second->fresh()->turn_state)->not->toBe(TurnState::WaitingForAccount)
        ->and($this->queue->acquire($this->account, $fastReview))->toBeTrue();

    $this->queue->release($this->account, $first);

    expect($this->queue->acquire($this->account, $second))->toBeTrue();
});

it('counts the deep reviews of threads that the signed-in person cannot see', function () {
    $this->account->update(['max_concurrent_deep_reviews' => 1]);
    $holder = accountWaiter($this->account, ['visibility' => 'private', 'owner_user_id' => User::factory()->create()->id], TurnState::Running);
    $holder->forceFill(['kind' => TaskRunKind::ReviewDeep, 'account_slot_held_at' => now()])->save();

    $this->actingAs(User::factory()->create());

    expect($this->queue->hasRoomForDeepReview($this->account))->toBeFalse();
});

/**
 * The real queue; only the sandbox and runner commands are faked.
 *
 * @param  list<int>  $failingThreadIds  threads whose sandbox wake throws
 * @return ArrayObject<int, int> the thread ids, in the order their turn was sent
 */
function wireAccountQueue(array $failingThreadIds = []): ArrayObject
{
    $sent = new ArrayObject;
    $sandbox = Mockery::mock(ThreadSandbox::class)->shouldIgnoreMissing();
    $sandbox->shouldReceive('ensureAwake')->andReturnUsing(fn (Thread $thread) => in_array($thread->id, $failingThreadIds, true)
        ? throw new RuntimeException('sandbox down')
        : SandboxWake::ready());
    $commands = Mockery::mock(ThreadCommands::class);
    $commands->shouldReceive('startRunner');
    $commands->shouldReceive('turn')->andReturnUsing(fn (Thread $thread) => $sent->append($thread->id));
    app()->instance(ThreadSandbox::class, $sandbox);
    app()->instance(ThreadCommands::class, $commands);

    return $sent;
}

it('starts waiting turns oldest first as the slot frees up', function () {
    [$holder] = accountRuns(1);
    $this->queue->acquire($this->account, $holder);
    $runs = [accountWaiter($this->account), accountWaiter($this->account), accountWaiter($this->account)];
    $sent = wireAccountQueue();

    app(ThreadTurns::class)->resumeWaiting();
    expect($sent->getArrayCopy())->toBe([]);

    foreach ([$holder, $runs[0], $runs[1]] as $index => $done) {
        $this->queue->release($this->account, $done->refresh());
        app(ThreadTurns::class)->resumeWaiting();
        expect($sent->getArrayCopy())->toBe(array_map(fn (TaskRun $run): int => $run->thread_id, array_slice($runs, 0, $index + 1)));
    }
});

it('fails a waiter that keeps failing to start on the fifth pass and runs the next', function () {
    $first = accountWaiter($this->account);
    $second = accountWaiter($this->account);
    $sent = wireAccountQueue([$first->thread_id]);

    foreach (range(1, 4) as $pass) {
        app(ThreadTurns::class)->resumeWaiting();
        expect($first->refresh()->turn_state)->toBe(TurnState::WaitingForAccount)
            ->and($second->refresh()->turn_state)->toBe(TurnState::WaitingForAccount);
    }

    app(ThreadTurns::class)->resumeWaiting();

    expect($first->refresh()->turn_state)->toBe(TurnState::Failed)
        ->and($first->thread->refresh()->lock_holder)->toBe(ThreadLockHolder::None)
        ->and($second->refresh()->turn_state)->toBe(TurnState::Running)
        ->and($sent->getArrayCopy())->toBe([$second->thread_id]);
});
