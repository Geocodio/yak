<?php

use App\Enums\RestoreStepStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Jobs\Threads\RestoreThreadPreviewJob;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRestoreStep;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Preview\ThreadPreviewStatus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ContractFixture;

beforeEach(function () {
    config(['yak.deployments.hostname_suffix' => 'yak.example.com']);
    Queue::fake();
    $owner = User::factory()->create(['name' => 'Test person']);
    $this->thread = appPreviewThread($owner, ['sandbox_state' => ThreadSandboxState::Destroyed]);
    $headers = phoneHeadersFor($owner);
    $this->restore = fn () => $this->postJson(appThreadPath($this->thread, '/preview/restore'), [], $headers);
});

it('starts one restore of a destroyed sandbox for two quick calls', function () {
    $response = ($this->restore)()->assertStatus(202)->assertExactJson(['status' => 'restoring']);
    ($this->restore)()->assertStatus(202)->assertExactJson(['status' => 'restoring']);

    ContractFixture::assertMatches('app', 'thread-preview-restore', $response->json());
    Queue::assertPushed(RestoreThreadPreviewJob::class, 1);

    $this->travel(301)->seconds();
    ($this->restore)()->assertStatus(202);
    Queue::assertPushed(RestoreThreadPreviewJob::class, 2);
});

it('answers the same while a restore or a turn runs', function (Closure $arrange) {
    $arrange($this->thread);

    ($this->restore)()->assertStatus(202)->assertExactJson(['status' => 'restoring']);

    Queue::assertNothingPushed();
})->with([
    'a running step' => [fn (Thread $thread) => ThreadRestoreStep::factory()->create(['thread_id' => $thread->id, 'status' => RestoreStepStatus::Running, 'started_at' => now()->subMinutes(9)])],
    'a busy sandbox' => [fn (Thread $thread) => $thread->update(['lock_holder' => ThreadLockHolder::Sandbox])],
    'a running turn' => [function (Thread $thread) {
        $task = YakTask::factory()->create(['thread_id' => $thread->id]);
        TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running]);
    }],
]);

it('starts again when a running step is older than the sandbox lock', function () {
    ThreadRestoreStep::factory()->create(['thread_id' => $this->thread->id, 'status' => RestoreStepStatus::Running, 'started_at' => now()->subMinutes(11)]);

    ($this->restore)()->assertStatus(202);

    Queue::assertPushed(RestoreThreadPreviewJob::class, 1);
});

it('retries a failed restore, also when its sandbox was already created', function () {
    $this->thread->update(['blocked_reason' => ThreadBlockReason::RestoreFailed]);
    ThreadRestoreStep::factory()->failed()->create(['thread_id' => $this->thread->id]);

    ($this->restore)()->assertStatus(202);
    Queue::assertPushed(RestoreThreadPreviewJob::class, 1);

    Cache::forget("thread-preview:restore:{$this->thread->id}");
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Running]);
    cachePreviewState($this->thread, 'starting_dev_server');

    ($this->restore)()->assertStatus(202)->assertExactJson(['status' => 'restoring']);
    Queue::assertPushed(RestoreThreadPreviewJob::class, 2);
});

it('answers the same after the last step while the dev server starts', function () {
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Running]);
    cachePreviewState($this->thread, 'starting_dev_server');
    ThreadRestoreStep::factory()->create(['thread_id' => $this->thread->id, 'status' => RestoreStepStatus::Succeeded, 'started_at' => now()->subMinute(), 'finished_at' => now()]);
    Cache::put("thread-preview:restore:{$this->thread->id}", true, 300);

    ($this->restore)()->assertStatus(202)->assertExactJson(['status' => 'restoring']);

    Queue::assertNothingPushed();
});

it('refuses a sandbox that is still there, a closed thread and a thread on a local machine', function () {
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Running]);
    cachePreviewState($this->thread, 'ready');
    ($this->restore)()->assertStatus(409)
        ->assertExactJson(['error' => 'nothing_to_restore', 'message' => 'The sandbox is still there, so there is nothing to restore.']);

    $this->thread->update(['status' => ThreadStatus::Closed]);
    ($this->restore)()->assertStatus(409)->assertExactJson(['error' => 'thread_closed', 'message' => 'This thread is closed.']);

    $this->thread->update(['status' => ThreadStatus::Open, 'owner_side' => 'device']);
    ($this->restore)()->assertStatus(409)->assertExactJson(['error' => 'thread_owned_by_device', 'message' => 'This thread runs on a local machine.']);

    Queue::assertNothingPushed();
});

it('starts the restore when the cache cannot remember it', function () {
    Exceptions::fake();
    Cache::partialMock()->shouldReceive('add')->with("thread-preview:restore:{$this->thread->id}", true, 300)->andThrow(new RuntimeException('cache down'));

    ($this->restore)()->assertStatus(202);

    Queue::assertPushed(RestoreThreadPreviewJob::class, 1);
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'cache down');
});

it('rebuilds nothing when the cache cannot say where a running sandbox stands', function (string $failing) {
    Exceptions::fake();
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Running]);

    if ($failing === 'has') {
        $this->mock(ThreadPreviewStatus::class)->shouldReceive('state')->andReturn('ready');
        Cache::partialMock()->shouldReceive('has')->with("thread-preview:restore:{$this->thread->id}")->andThrow(new RuntimeException('cache down'));
    } else {
        Cache::partialMock()->shouldReceive('get')->andThrow(new RuntimeException('cache down'));
    }

    ($this->restore)()->assertStatus(409)->assertJsonPath('error', 'nothing_to_restore');

    Exceptions::assertReported(RuntimeException::class);
    Queue::assertNothingPushed();
})->with(['has', 'get']);
