<?php

use App\DataTransferObjects\PreviewManifest;
use App\Enums\RestoreStepName;
use App\Enums\RestoreStepStatus;
use App\Enums\ThreadBlockReason;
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

beforeEach(function () {
    Queue::fake();
    $this->mock(DeploymentContainerManager::class)->shouldReceive('resolveContainerIp')->andReturn('10.0.0.7');
    $this->waker = app(ThreadPreviewWaker::class);
});

/** @return list<string> */
function previewSandboxOperations(): array
{
    return array_column(app(SandboxManager::class)->calls, 'operation');
}

function queueStoppedDevServer(): void
{
    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\n");
    queueSandboxOutput('refused', 7);
}

/** A running preview that answered its health check once, after which the check expired. */
function previewWithExpiredCheck(): Thread
{
    $thread = previewSandboxThread(['sandbox_ip' => '10.0.0.7', 'sandbox_state_changed_at' => now()->subMinute()]);
    queueHealthyPreview();
    app(ThreadPreviewWaker::class)->wake($thread);
    test()->travel(31)->seconds();

    return $thread;
}

it('answers ready at once from the recorded address when the dev server is healthy', function () {
    Sleep::fake();
    Process::preventStrayProcesses();
    $thread = previewSandboxThread(['sandbox_ip' => '10.0.0.5']);
    queueHealthyPreview();

    $outcome = $this->waker->wake($thread);

    expect([$outcome->state, $outcome->host, $outcome->port])->toBe(['ready', '10.0.0.5', 3000])
        ->and($this->waker->requestWake($thread)->state)->toBe('ready');
    Sleep::assertNeverSlept();
    Queue::assertNothingPushed();
});

it('looks the address up once, with the runner server in the name, and records it', function () {
    $this->mock(DeploymentContainerManager::class)->shouldReceive('resolveContainerIp')->once()->with('runner-1:yak-thread-5')->andReturn('10.0.0.9');
    $thread = previewSandboxThread(['sandbox_host' => 'runner-1', 'sandbox_container' => 'yak-thread-5']);
    queueHealthyPreview();

    app(ThreadPreviewWaker::class)->wake($thread);

    expect(app(ThreadPreviewWaker::class)->wake($thread)->host)->toBe('10.0.0.9')
        ->and($thread->fresh()->sandbox_ip)->toBe('10.0.0.9');
});

it('wakes a sleeping sandbox once for repeated calls, without starting a server that answers', function (string $state, string $operation) {
    $thread = Thread::factory()->{$state}()->create();
    queueHealthyPreview(3);

    $states = [$this->waker->wake($thread)->state, $this->waker->wake($thread->fresh())->state, $this->waker->wake($thread->fresh())->state];

    expect($states)->toBe(['ready', 'ready', 'ready'])
        ->and(array_count_values(previewSandboxOperations())[$operation])->toBe(1);
    Queue::assertNotPushed(StartThreadPreviewJob::class);
})->with([['paused', 'resume'], ['stopped', 'start']]);

it('counts a wake on the share of the owner', function () {
    $owner = User::factory()->create();
    $thread = Thread::factory()->stopped()->create(['owner_user_id' => $owner->id]);
    queueHealthyPreview();

    $this->waker->wake($thread);

    expect(app(SandboxCapacity::class)->awakeCountFor($owner->id))->toBe(1);
});

it('waits for a free sandbox at the limit', function () {
    config(['yak.threads.awake_cap' => 1]);
    previewSandboxThread();

    expect($this->waker->wake(Thread::factory()->stopped()->create())->state)->toBe('waiting_for_slot');
});

it('returns at once while the dev server starts', function () {
    Sleep::fake();
    queueStoppedDevServer();

    $outcome = $this->waker->wake(previewSandboxThread());

    expect($outcome->state)->toBe('waking')->and($outcome->steps)->toBe(['Starting the dev server']);
    Sleep::assertNeverSlept();
    Queue::assertPushed(StartThreadPreviewJob::class, 1);
});

it('starts no dev server while the sandbox is still being built, and does once the build ended or died', function (?ThreadBlockReason $block) {
    $thread = previewSandboxThread(['blocked_reason' => $block]);
    $setup = ThreadRestoreStep::factory()->create(['thread_id' => $thread->id, 'step' => RestoreStepName::RunSetupScript, 'status' => RestoreStepStatus::Running, 'started_at' => now()]);

    expect($this->waker->wake($thread)->state)->toBe('waking')
        ->and(previewSandboxOperations())->toBe([]);
    Queue::assertNothingPushed();

    $block === null ? $this->travel(11)->minutes() : $setup->update(['status' => RestoreStepStatus::Succeeded]);
    queueStoppedDevServer();
    $this->waker->wake($thread->fresh());

    Queue::assertPushed(StartThreadPreviewJob::class, 1);
})->with(['a build that died' => [null], 'a new try after a failed one' => [ThreadBlockReason::RestoreFailed]]);

it('starts no dev server on the copied sandbox of a sub-thread before its first start ended', function () {
    $thread = previewSandboxThread(['start_requested_at' => now()]);

    expect($this->waker->wake($thread)->state)->toBe('waking')
        ->and(previewSandboxOperations())->toBe([]);

    app(ChildSpawner::class)->finishStartRequest($thread->id);
    queueStoppedDevServer();
    $this->waker->wake($thread);

    Queue::assertPushed(StartThreadPreviewJob::class, 1);
});

it('never wakes or restores a thread that has nothing to wake', function (array $states, string $outcome) {
    $factory = Thread::factory()->stopped();
    foreach ($states as $state) {
        $factory = $factory->{$state}();
    }
    $thread = $factory->create();

    expect($this->waker->wake($thread)->state)->toBe($outcome)
        ->and($this->waker->requestWake($thread)->state)->toBe($outcome)
        ->and(previewSandboxOperations())->toBe([]);
    Queue::assertNothingPushed();
})->with([
    'closed' => [['closed'], 'closed'],
    'local machine' => [['ownedByDevice'], 'local_machine'],
    'destroyed' => [['destroyed'], 'destroyed'],
]);

it('queues the wake for a visit of a sleeping preview without doing it', function () {
    $thread = Thread::factory()->stopped()->create();

    $outcome = $this->waker->requestWake($thread);

    expect($outcome->state)->toBe('waking')->and($outcome->steps)->toBe(['Waking the sandbox'])
        ->and(previewSandboxOperations())->toBe([]);
    Queue::assertPushed(WakeThreadPreviewJob::class, fn (WakeThreadPreviewJob $job): bool => $job->threadId === $thread->id
        && ! $job->retryFailure && $job->queue === 'yak-deployments' && $job->uniqueId() === (string) $thread->id);
});

it('wakes the sandbox in the queued job', function () {
    $thread = Thread::factory()->paused()->create();
    queueHealthyPreview();

    (new WakeThreadPreviewJob($thread->id))->handle($this->waker);

    expect(previewSandboxOperations())->toContain('resume');
});

it('queues a failed start again only when a person retries', function () {
    $thread = previewSandboxThread();
    Cache::put("thread-preview:state:{$thread->id}", 'failing', 600);

    expect($this->waker->requestWake($thread)->state)->toBe('failing');
    Queue::assertNothingPushed();

    $this->waker->requestWake($thread, true);
    Queue::assertPushed(WakeThreadPreviewJob::class, fn (WakeThreadPreviewJob $job): bool => $job->retryFailure);
});

it('serves a preview with an expired health check to the proxy while the check is renewed, and only to the proxy', function (bool $acceptsExpiredCheck, string $state) {
    $thread = previewWithExpiredCheck();

    $outcome = $this->waker->requestWake($thread, acceptsExpiredCheck: $acceptsExpiredCheck);

    expect($outcome->state)->toBe($state);
    Queue::assertPushed(WakeThreadPreviewJob::class, 1);
})->with(['the proxy' => [true, 'ready'], 'any other caller' => [false, 'waking']]);

it('stops serving a preview once the last health check no longer holds', function (string $what) {
    $thread = previewWithExpiredCheck();
    match ($what) {
        'the renewed check failed' => [queueStoppedDevServer(), $this->waker->wake($thread)],
        'the check could not run' => (new WakeThreadPreviewJob($thread->id))->failed(new RuntimeException('no answer')),
        'the sandbox was paused and resumed' => $thread->forceFill(['sandbox_state_changed_at' => now()])->save(),
    };

    expect($this->waker->requestWake($thread, acceptsExpiredCheck: true)->state)->toBe('waking');
})->with(['the renewed check failed', 'the check could not run', 'the sandbox was paused and resumed']);

it('keeps a failed start failed when a later wake breaks', function () {
    $thread = previewSandboxThread();
    Cache::put("thread-preview:state:{$thread->id}", 'failing');

    (new WakeThreadPreviewJob($thread->id))->failed(null);

    expect(app(ThreadPreviewDevServer::class)->state($thread))->toBe('failing');
});

it('finds the port of a declared app', function () {
    $thread = previewSandboxThread();
    app(ThreadPreviewDevServer::class)->cacheManifest($thread, PreviewManifest::fromArray(['port' => 3000, 'apps' => [
        ['name' => 'web', 'default' => true], ['name' => 'api', 'port' => 5173], ['name' => 'docs'],
    ]]));

    expect($this->waker->portForApp($thread, 'api'))->toBe(5173)
        ->and($this->waker->portForApp($thread, 'docs'))->toBe(3000)
        ->and($this->waker->portForApp($thread, 'web'))->toBeNull()
        ->and($this->waker->portForApp($thread, 'nope'))->toBeNull();
});
