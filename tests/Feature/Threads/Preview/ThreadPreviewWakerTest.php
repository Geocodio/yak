<?php

use App\DataTransferObjects\PreviewManifest;
use App\Enums\RestoreStepName;
use App\Enums\RestoreStepStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSandboxState;
use App\Jobs\Threads\StartThreadPreviewJob;
use App\Jobs\Threads\WakeThreadPreviewJob;
use App\Models\Thread;
use App\Models\ThreadRestoreStep;
use App\Models\User;
use App\Services\DeploymentContainerManager;
use App\Services\Stacks\ChildSpawner;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use App\Services\Threads\Preview\ThreadPreviewWaker;
use App\Services\Threads\SandboxCapacity;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

require_once __DIR__ . '/../../../Support/ThreadPreviewHelpers.php';

beforeEach(function () {
    $this->mock(DeploymentContainerManager::class)->shouldReceive('resolveContainerIp')->andReturn('10.0.0.7');
});

function wakeOperations(): array
{
    return array_column(app(SandboxManager::class)->calls, 'operation');
}

it('is ready without sleeping when the dev server is healthy', function () {
    Sleep::fake();
    $thread = previewSandboxThread();
    queueHealthyPreview();

    $outcome = app(ThreadPreviewWaker::class)->wake($thread);

    expect($outcome->state)->toBe('ready')->and($outcome->host)->toBe('10.0.0.7')->and($outcome->port)->toBe(3000);
    Sleep::assertNeverSlept();
});

it('resumes a paused sandbox', function () {
    $thread = Thread::factory()->paused()->create();
    queueHealthyPreview();

    $outcome = app(ThreadPreviewWaker::class)->wake($thread);

    expect($outcome->state)->toBe('ready')->and(wakeOperations())->toContain('resume');
});

it('resumes a paused sandbox without rerunning cold_start when the dev server still answers', function () {
    Queue::fake();
    $thread = Thread::factory()->paused()->create();
    queueHealthyPreview();

    $outcome = app(ThreadPreviewWaker::class)->wake($thread, 10);

    expect($outcome->state)->toBe('ready');
    Queue::assertNotPushed(StartThreadPreviewJob::class);
});

it('starts a stopped sandbox once for five concurrent calls', function () {
    $thread = Thread::factory()->stopped()->create();
    queueHealthyPreview(6);

    $outcomes = collect(range(1, 5))->map(fn () => app(ThreadPreviewWaker::class)->wake(Thread::withoutGlobalScopes()->find($thread->id)));

    expect($outcomes->pluck('state')->unique()->all())->toBe(['ready'])
        ->and(array_count_values(wakeOperations())['start'])->toBe(1);
});

it('returns waking without sleeping while the dev server starts', function () {
    Queue::fake();
    Sleep::fake();
    $thread = previewSandboxThread();
    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\n");
    queueSandboxOutput('refused', 7);

    $outcome = app(ThreadPreviewWaker::class)->wake($thread);

    expect($outcome->state)->toBe('waking')->and($outcome->steps)->toContain('Starting the dev server');
    Sleep::assertNeverSlept();
    Queue::assertPushed(StartThreadPreviewJob::class, fn (StartThreadPreviewJob $job): bool => $job->queue === 'yak-deployments' && $job->timeout === 900);
});

it('starts no dev server while the sandbox is still being built, and does once the build ended or died', function () {
    Queue::fake();
    $thread = previewSandboxThread();
    ThreadRestoreStep::factory()->create(['thread_id' => $thread->id, 'position' => 1, 'step' => RestoreStepName::CreateSandbox, 'status' => RestoreStepStatus::Succeeded, 'started_at' => now()]);
    $setup = ThreadRestoreStep::factory()->create(['thread_id' => $thread->id, 'position' => 3, 'step' => RestoreStepName::RunSetupScript, 'status' => RestoreStepStatus::Running, 'started_at' => now()]);

    expect(app(ThreadPreviewWaker::class)->wake($thread)->state)->toBe('waking')
        ->and(app(SandboxManager::class)->calls)->toBe([]);
    Queue::assertNotPushed(StartThreadPreviewJob::class);

    $wakes = function () use ($thread): void {
        queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\n");
        queueSandboxOutput('refused', 7);
        Cache::flush();
        app(ThreadPreviewWaker::class)->wake($thread->fresh());
    };

    $this->travel(11)->minutes();
    $wakes();
    Queue::assertPushed(StartThreadPreviewJob::class, 1);

    $setup->update(['status' => RestoreStepStatus::Succeeded, 'started_at' => now()]);
    $wakes();
    Queue::assertPushed(StartThreadPreviewJob::class, 2);
});

it('starts no dev server while a new try builds the sandbox, although the block of the failed one still stands', function () {
    Queue::fake();
    $thread = previewSandboxThread();
    $thread->update(['blocked_reason' => ThreadBlockReason::RestoreFailed]);
    ThreadRestoreStep::factory()->create(['thread_id' => $thread->id, 'step' => RestoreStepName::RunSetupScript, 'status' => RestoreStepStatus::Running, 'started_at' => now()]);

    expect(app(ThreadPreviewWaker::class)->wake($thread)->state)->toBe('waking')
        ->and(app(SandboxManager::class)->calls)->toBe([]);
    Queue::assertNotPushed(StartThreadPreviewJob::class);
});

it('starts no dev server on the copied sandbox of a sub-thread before its first start ended', function () {
    Queue::fake();
    $thread = previewSandboxThread();
    $thread->update(['start_requested_at' => now()]);

    expect(app(ThreadPreviewWaker::class)->wake($thread)->state)->toBe('waking')
        ->and(app(SandboxManager::class)->calls)->toBe([]);

    app(ChildSpawner::class)->finishStartRequest($thread->id);
    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\n");
    queueSandboxOutput('refused', 7);
    app(ThreadPreviewWaker::class)->wake($thread);

    Queue::assertPushed(StartThreadPreviewJob::class, 1);
});

it('returns waiting_for_slot at the cap with nothing to evict', function () {
    config(['yak.threads.awake_cap' => 1]);
    previewSandboxThread();
    $thread = Thread::factory()->stopped()->create();

    expect(app(ThreadPreviewWaker::class)->wake($thread)->state)->toBe('waiting_for_slot');
});

it('wakes on the owner share even when a teammate asks', function () {
    $owner = User::factory()->create();
    $thread = Thread::factory()->stopped()->create(['owner_user_id' => $owner->id]);
    queueHealthyPreview(2);

    $outcome = app(ThreadPreviewWaker::class)->wake($thread);

    expect($outcome->state)->toBe('ready')->and(app(SandboxCapacity::class)->awakeCountFor($owner->id))->toBe(1);
});

it('does not restore a destroyed sandbox of an open thread', function () {
    $thread = Thread::factory()->destroyed()->create();

    $outcome = app(ThreadPreviewWaker::class)->wake($thread);

    expect($outcome->state)->toBe('destroyed')->and(wakeOperations())->toBe([])
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed);
});

it('never wakes a closed or local machine thread', function (string $state, string $factoryState) {
    $thread = Thread::factory()->stopped()->{$factoryState}()->create();

    expect(app(ThreadPreviewWaker::class)->wake($thread)->state)->toBe($state)->and(wakeOperations())->toBe([]);
})->with([['closed', 'closed'], ['local_machine', 'ownedByDevice']]);

it('answers ready from the recorded sandbox ip without running incus', function () {
    Process::fake();
    $thread = previewSandboxThread(['sandbox_ip' => '10.0.0.5']);
    queueHealthyPreview();

    $outcome = app(ThreadPreviewWaker::class)->wake($thread);

    expect($outcome->state)->toBe('ready')->and($outcome->host)->toBe('10.0.0.5');
    Process::assertNothingRan();
});

it('resolves and records the ip once when the record has none', function () {
    $thread = previewSandboxThread();
    queueHealthyPreview(2);

    app(ThreadPreviewWaker::class)->wake($thread);
    app(ThreadPreviewWaker::class)->wake($thread);

    expect($thread->fresh()->sandbox_ip)->toBe('10.0.0.7');
});

it('answers a visit at once and queues the wake when the preview is not ready', function () {
    Queue::fake();
    Process::preventStrayProcesses();
    $thread = Thread::factory()->stopped()->create();

    $outcome = app(ThreadPreviewWaker::class)->requestWake($thread);

    expect($outcome->state)->toBe('waking')->and($outcome->steps)->toBe(['Waking the sandbox'])
        ->and(wakeOperations())->toBe([]);
    Queue::assertPushed(WakeThreadPreviewJob::class, fn (WakeThreadPreviewJob $job): bool => $job->threadId === $thread->id && $job->retryFailure === false);
});

it('serves a ready preview without queueing anything', function () {
    Queue::fake();
    $thread = previewSandboxThread(['sandbox_ip' => '10.0.0.5']);
    app(ThreadPreviewDevServer::class)->cacheManifest($thread, PreviewManifest::fromArray(['port' => 3000, 'health_probe_path' => '/up']));
    queueHealthyPreview();
    app(ThreadPreviewWaker::class)->wake($thread);
    Process::preventStrayProcesses();

    expect(app(ThreadPreviewWaker::class)->requestWake($thread)->state)->toBe('ready');
    Queue::assertNothingPushed();
});

it('does not queue a failed start again unless a person retries', function () {
    Queue::fake();
    $thread = previewSandboxThread();
    Cache::put("thread-preview:state:{$thread->id}", 'failing', 600);

    expect(app(ThreadPreviewWaker::class)->requestWake($thread)->state)->toBe('failing');
    Queue::assertNothingPushed();

    app(ThreadPreviewWaker::class)->requestWake($thread, true);
    Queue::assertPushed(WakeThreadPreviewJob::class, fn (WakeThreadPreviewJob $job): bool => $job->retryFailure === true);
});

it('wakes the sandbox and starts the dev server in the queued job', function () {
    $thread = Thread::factory()->paused()->create();
    queueHealthyPreview();

    (new WakeThreadPreviewJob($thread->id))->handle(app(ThreadPreviewWaker::class));

    expect(wakeOperations())->toContain('resume');
});

it('resolves the ip of a sandbox on a runner server with its joined name', function () {
    $this->mock(DeploymentContainerManager::class)->shouldReceive('resolveContainerIp')->once()->with('runner-1:yak-thread-5')->andReturn('10.0.0.9');
    $thread = previewSandboxThread(['sandbox_host' => 'runner-1', 'sandbox_container' => 'yak-thread-5']);
    queueHealthyPreview();

    expect(app(ThreadPreviewWaker::class)->wake($thread)->host)->toBe('10.0.0.9');
});

it('keeps serving a ready preview while the expired health check is renewed in the background', function () {
    $this->travelTo(now()->startOfSecond());
    $thread = previewSandboxThread(['sandbox_ip' => '10.0.0.7', 'sandbox_state_changed_at' => now()->subMinute()]);
    queueHealthyPreview();
    app(ThreadPreviewWaker::class)->wake($thread);
    Queue::fake();

    expect(app(ThreadPreviewWaker::class)->requestWake($thread, acceptsExpiredCheck: true)->state)->toBe('ready');
    Queue::assertNothingPushed();

    $this->travel(31)->seconds();

    $outcome = app(ThreadPreviewWaker::class)->requestWake($thread, acceptsExpiredCheck: true);

    expect($outcome->state)->toBe('ready')->and($outcome->port)->toBe(3000);
    Queue::assertPushed(WakeThreadPreviewJob::class, 1);
});

it('stops serving a preview once the renewed health check failed', function () {
    $thread = previewSandboxThread(['sandbox_ip' => '10.0.0.7', 'sandbox_state_changed_at' => now()->subMinutes(2)]);
    queueHealthyPreview();
    app(ThreadPreviewWaker::class)->wake($thread);
    Queue::fake();
    $this->travel(31)->seconds();
    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\n");
    queueSandboxOutput('refused', 7);

    app(ThreadPreviewWaker::class)->wake($thread);

    expect(app(ThreadPreviewWaker::class)->requestWake($thread, acceptsExpiredCheck: true)->state)->toBe('waking');
});

it('shows the waking page after the sandbox was paused and resumed since the last health check', function () {
    $thread = previewSandboxThread(['sandbox_ip' => '10.0.0.7', 'sandbox_state_changed_at' => now()->subMinute()]);
    queueHealthyPreview();
    app(ThreadPreviewWaker::class)->wake($thread);
    Queue::fake();
    $this->travel(31)->seconds();
    $thread->forceFill(['sandbox_state_changed_at' => now()])->save();

    expect(app(ThreadPreviewWaker::class)->requestWake($thread, acceptsExpiredCheck: true)->state)->toBe('waking');
});

it('makes a caller without a retry page wait for the renewed health check', function () {
    $thread = previewSandboxThread(['sandbox_ip' => '10.0.0.7', 'sandbox_state_changed_at' => now()->subMinute()]);
    queueHealthyPreview();
    app(ThreadPreviewWaker::class)->wake($thread);
    Queue::fake();
    $this->travel(31)->seconds();

    expect(app(ThreadPreviewWaker::class)->requestWake($thread)->state)->toBe('waking');
    Queue::assertPushed(WakeThreadPreviewJob::class, 1);
});

it('stops serving a preview when the renewed health check could not run', function () {
    $thread = previewSandboxThread(['sandbox_ip' => '10.0.0.7', 'sandbox_state_changed_at' => now()->subMinute()]);
    queueHealthyPreview();
    app(ThreadPreviewWaker::class)->wake($thread);
    Queue::fake();
    $this->travel(31)->seconds();

    (new WakeThreadPreviewJob($thread->id))->failed(new RuntimeException('the sandbox did not answer'));

    expect(app(ThreadPreviewWaker::class)->requestWake($thread, acceptsExpiredCheck: true)->state)->toBe('waking');
});

it('keeps a failed start failed when a later wake breaks', function () {
    $thread = previewSandboxThread();
    Cache::put("thread-preview:state:{$thread->id}", 'failing');

    (new WakeThreadPreviewJob($thread->id))->failed(null);

    expect(app(ThreadPreviewDevServer::class)->state($thread))->toBe('failing');
});
