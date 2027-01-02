<?php

use App\DataTransferObjects\PreviewWakeOutcome;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Jobs\Threads\WakeThreadPreviewJob;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Preview\ThreadPreviewWaker;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config(['yak.deployments.hostname_suffix' => 'yak.example.com']);
    $this->owner = User::factory()->create(['name' => 'Test person']);
    $this->thread = appPreviewThread($this->owner);
    $headers = phoneHeadersFor($this->owner);
    $this->warm = fn (string $query = '') => $this->postJson(appThreadPath($this->thread, '/preview/warm' . $query), [], $headers);
});

it('answers at once and queues the wake', function () {
    Queue::fake();
    Process::preventStrayProcesses();

    ($this->warm)()->assertNoContent();

    expect(app(SandboxManager::class)->calls)->toBe([])
        ->and($this->thread->fresh()->preview_last_request_at->toDateTimeString())->toBe(now()->toDateTimeString());
    Queue::assertPushed(WakeThreadPreviewJob::class, fn (WakeThreadPreviewJob $job) => $job->threadId === $this->thread->id && $job->retryFailure === false);
});

it('wakes once in five seconds for the web and the app, except for a retry', function () {
    $retries = [];
    $this->mock(ThreadPreviewWaker::class)->shouldReceive('requestWake')->andReturnUsing(function (Thread $thread, bool $retry = false) use (&$retries) {
        $retries[] = $retry;

        return PreviewWakeOutcome::waking([]);
    });

    $this->actingAs($this->owner)->postJson(route('threads.preview.warm', $this->thread))->assertOk();
    ($this->warm)()->assertNoContent();
    expect($retries)->toBe([false]);

    ($this->warm)('?retry=1')->assertNoContent();
    expect($retries)->toBe([false, true]);

    $this->travel(6)->seconds();
    ($this->warm)()->assertNoContent();
    expect($retries)->toBe([false, true, false]);
});

it('wakes nothing for a sandbox that a visit cannot wake', function () {
    foreach ([
        ['sandbox_state' => ThreadSandboxState::None, 'sandbox_container' => null],
        ['sandbox_state' => ThreadSandboxState::Destroyed],
        ['sandbox_state' => ThreadSandboxState::Running, 'owner_side' => 'device'],
        ['owner_side' => 'yak', 'status' => ThreadStatus::Closed],
    ] as $attributes) {
        $this->thread->forceFill($attributes)->save();
        $this->travel(6)->seconds();
        Queue::fake();

        ($this->warm)()->assertNoContent();

        Queue::assertNothingPushed();
    }

    expect(app(SandboxManager::class)->calls)->toBe([]);
});

it('answers 204 when the wake fails', function () {
    Exceptions::fake();
    $this->mock(ThreadPreviewWaker::class)->shouldReceive('requestWake')->once()->andThrow(new RuntimeException('sandbox exploded'));

    ($this->warm)()->assertNoContent();

    Exceptions::assertReported(RuntimeException::class);
});

it('wakes nothing while the cache is down', function () {
    Exceptions::fake();
    Cache::partialMock()->shouldReceive('add')->with("thread-preview:warm:{$this->thread->id}", true, 5)->andThrow(new RuntimeException('cache down'));
    $this->mock(ThreadPreviewWaker::class)->shouldNotReceive('requestWake');

    ($this->warm)()->assertNoContent();

    Exceptions::assertReported(RuntimeException::class);
});
