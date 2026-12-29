<?php

use App\Enums\RestoreStepStatus;
use App\Enums\ThreadSandboxState;
use App\Jobs\Threads\RestoreThreadPreviewJob;
use App\Models\ThreadRestoreStep;
use App\Models\User;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->owner = User::factory()->create();
    $this->thread = previewSandboxThread(['owner_user_id' => $this->owner->id, 'sandbox_state' => ThreadSandboxState::Destroyed, 'sandbox_container' => null]);
    $this->restore = fn () => $this->actingAs($this->owner)->postJson("/threads/{$this->thread->public_id}/preview/restore");
});

it('queues one restore for two clicks', function () {
    ($this->restore)()->assertStatus(202)->assertExactJson(['ok' => true]);
    ($this->restore)()->assertStatus(202);

    Queue::assertPushed(RestoreThreadPreviewJob::class, 1);
});

it('refuses a restore that cannot run', function (array $thread, ?string $message) {
    $this->thread->update($thread);

    $response = ($this->restore)()->assertStatus(422);

    if ($message !== null) {
        $response->assertExactJson(['message' => $message]);
    }
    Queue::assertNothingPushed();
})->with([
    'the sandbox is still there' => [['sandbox_state' => ThreadSandboxState::Running], 'The sandbox is still there, so there is nothing to restore.'],
    'a closed thread' => [['status' => 'closed'], 'This thread is closed.'],
    'a local machine' => [['owner_side' => 'device'], 'This thread runs on a local machine.'],
]);

it('answers 202 without a second job while a restore step runs', function () {
    ThreadRestoreStep::factory()->create(['thread_id' => $this->thread->id, 'status' => RestoreStepStatus::Running, 'started_at' => now()->subMinute()]);

    ($this->restore)()->assertStatus(202);

    Queue::assertNothingPushed();
});

it('queues a new restore when the running step belongs to a job that died', function () {
    ThreadRestoreStep::factory()->create(['thread_id' => $this->thread->id, 'status' => RestoreStepStatus::Running, 'started_at' => now()->subSeconds(601)]);

    ($this->restore)()->assertStatus(202);

    Queue::assertPushed(RestoreThreadPreviewJob::class, 1);
});

it('tries again after a failed restore whatever the sandbox state says', function () {
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Stopped, 'blocked_reason' => 'restore_failed']);

    ($this->restore)()->assertStatus(202);

    Queue::assertPushed(RestoreThreadPreviewJob::class, 1);
});

it('starts the dev server after a successful restore only, and frees the next click either way', function (bool $isRestored) {
    Cache::put("thread-preview:restore:{$this->thread->id}", true);
    $this->mock(ThreadSandbox::class)->shouldReceive('restore')->once()->andReturn($isRestored);
    $this->mock(ThreadPreviewDevServer::class)->shouldReceive('ensureStarted')->times($isRestored ? 1 : 0)->andReturn('starting');

    app()->call([new RestoreThreadPreviewJob($this->thread), 'handle']);

    expect(Cache::has("thread-preview:restore:{$this->thread->id}"))->toBeFalse();
})->with([true, false]);
