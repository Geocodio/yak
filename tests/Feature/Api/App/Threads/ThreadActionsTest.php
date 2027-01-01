<?php

use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnState;
use App\Jobs\RetryThreadRestoreJob;
use App\Models\ClaudeAccount;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadBusy;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ContractFixture;

require_once __DIR__ . '/../../../../Support/ThreadTurnsHelpers.php';

/** @return array{0: Thread, 1: User, 2: YakTask} */
function actionThread(array $state = []): array
{
    $user = User::factory()->create(['name' => 'Test person']);
    $thread = privateThreadOf($user, ['title' => 'Retry failed uploads', 'repo' => 'example/api', ...$state]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'started_by_user_id' => $user->id]);

    return [$thread, $user, $task];
}

function guardStoppedRun(Thread $thread, YakTask $task, TurnState $state = TurnState::StoppedByGuard): TaskRun
{
    return TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => $state]);
}

it('stops a running turn and answers stopping when idle', function () {
    [$thread, $user, $task] = actionThread();
    $run = guardStoppedRun($thread, $task, TurnState::Running);
    $headers = phoneHeadersFor($user);

    $first = $this->postJson(appThreadPath($thread, '/stop'), [], $headers)->assertOk()->assertExactJson(['status' => 'stopping']);
    $this->postJson(appThreadPath($thread, '/stop'), [], $headers)->assertOk()->assertExactJson(['status' => 'stopping']);

    expect($run->fresh()->turn_state)->toBe(TurnState::Interrupted);
    ContractFixture::assertMatches('app', 'thread-stop', $first->json());
});

it('continues a turn stopped by the guard once', function () {
    [$thread, $user, $task] = actionThread();
    guardStoppedRun($thread, $task);
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    $thread->forceFill(['claude_account_id' => ClaudeAccount::factory()->create()->id, 'model' => 'sonnet'])->save();
    $headers = phoneHeadersFor($user);

    $first = $this->postJson(appThreadPath($thread, '/continue'), [], $headers)->assertOk()->assertExactJson(['status' => 'continued']);
    $this->postJson(appThreadPath($thread, '/continue'), [], $headers)->assertOk()->assertExactJson(['status' => 'continued']);

    expect(TaskRun::query()->where('thread_id', $thread->id)->count())->toBe(2)
        ->and(TaskRun::query()->where('thread_id', $thread->id)->latest('id')->first()->prompt)->toBe("[Yak: request from {$user->name}]\n\nContinue.");
    ContractFixture::assertMatches('app', 'thread-continue', $first->json());
});

it('refuses continue with its code', function (array $state, ?TurnState $lastRun, string $code, string $message) {
    [$thread, $user, $task] = actionThread($state);
    if ($lastRun !== null) {
        guardStoppedRun($thread, $task, $lastRun);
    }

    $this->postJson(appThreadPath($thread, '/continue'), [], phoneHeadersFor($user))
        ->assertStatus(409)->assertJsonPath('error', $code)->assertJsonPath('message', $message);
})->with([
    'closed' => [['status' => 'closed', 'closed_at' => '2026-11-01 12:00:00'], TurnState::StoppedByGuard, 'thread_closed', 'This thread is closed.'],
    'device owned' => [['owner_side' => 'device'], TurnState::StoppedByGuard, 'thread_owned_by_device', 'Your computer is working on this thread. Hand it back to Yak before continuing.'],
    'completed' => [[], TurnState::Completed, 'nothing_to_continue', 'There is nothing to continue.'],
    'no runs' => [[], null, 'nothing_to_continue', 'There is nothing to continue.'],
]);

it('handles a thread with no tasks', function () {
    Queue::fake();
    $user = User::factory()->create();
    $thread = privateThreadOf($user, ['title' => 'Empty thread', 'repo' => 'example/api']);
    $headers = phoneHeadersFor($user);

    $this->postJson(appThreadPath($thread, '/stop'), [], $headers)->assertOk()->assertExactJson(['status' => 'stopping']);
    $this->postJson(appThreadPath($thread, '/continue'), [], $headers)
        ->assertStatus(409)->assertJsonPath('error', 'nothing_to_continue')->assertJsonPath('message', 'There is nothing to continue.');
    $this->postJson(appThreadPath($thread, '/restore/retry'), [], $headers)
        ->assertStatus(409)->assertJsonPath('error', 'nothing_to_restore')->assertJsonPath('message', 'Nothing needs restoring.');
    Queue::assertNotPushed(RetryThreadRestoreJob::class);
});

it('answers 503 unavailable when the stop command cannot reach Redis', function () {
    [$thread, $user] = actionThread();
    $this->mock(ThreadTurns::class)->shouldReceive('stop')->once()->andThrow(new RedisException('Connection refused'));

    $this->postJson(appThreadPath($thread, '/stop'), [], phoneHeadersFor($user))
        ->assertStatus(503)->assertExactJson(['error' => 'unavailable', 'message' => 'Yak cannot answer right now. Try again in a moment.']);
});

it('refuses continue with turn_running while the thread is busy', function () {
    [$thread, $user, $task] = actionThread();
    guardStoppedRun($thread, $task);
    $this->mock(ThreadTurns::class)->shouldReceive('start')->once()->andThrow(new ThreadBusy('busy'));

    $this->postJson(appThreadPath($thread, '/continue'), [], phoneHeadersFor($user))
        ->assertStatus(409)->assertJsonPath('error', 'turn_running')->assertJsonPath('message', 'This thread is already working. Give it a moment.');
});

it('retries a failed restore once', function () {
    Queue::fake();
    [$thread, $user] = actionThread(['blocked_reason' => ThreadBlockReason::RestoreFailed]);
    $headers = phoneHeadersFor($user);

    $first = $this->postJson(appThreadPath($thread, '/restore/retry'), [], $headers)->assertOk()->assertExactJson(['status' => 'restoring']);
    $thread->forceFill(['lock_holder' => ThreadLockHolder::Sandbox, 'lock_turn_id' => 'restore'])->save();
    $this->postJson(appThreadPath($thread, '/restore/retry'), [], $headers)->assertOk()->assertExactJson(['status' => 'restoring']);

    Queue::assertPushed(RetryThreadRestoreJob::class, 1);
    ContractFixture::assertMatches('app', 'thread-restore-retry', $first->json());
});

it('refuses to restore a closed thread', function () {
    Queue::fake();
    [$thread, $user] = actionThread(['status' => 'closed', 'closed_at' => now(), 'blocked_reason' => ThreadBlockReason::RestoreFailed]);

    $this->postJson(appThreadPath($thread, '/restore/retry'), [], phoneHeadersFor($user))->assertStatus(409)->assertJsonPath('error', 'thread_closed');
    Queue::assertNothingPushed();
});
