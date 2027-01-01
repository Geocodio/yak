<?php

use App\DataTransferObjects\ResolvedAccount;
use App\Enums\SandboxWarmupState;
use App\Enums\TaskMode;
use App\Enums\ThreadBlockReason;
use App\Jobs\Threads\DeleteWarmSandboxJob;
use App\Jobs\Threads\ExpireWarmSandboxJob;
use App\Jobs\Threads\WarmSandboxJob;
use App\Models\ClaudeAccount;
use App\Models\Dataset;
use App\Models\Repository;
use App\Models\SandboxWarmup;
use App\Models\Thread;
use App\Models\User;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\IncusSandboxManager;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\ThreadStarter;
use App\Services\Threads\WarmSandboxes;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

function leaseHost(string $availableKilobytes = '67108864'): void
{
    $meminfo = "MemTotal:       134217728 kB\nMemAvailable:   {$availableKilobytes} kB\n";
    app()->instance(SandboxManager::class, new IncusThreadSandboxManager(app(IncusSandboxManager::class), app(SandboxServers::class), fn (string $path): ?string => $path === '/proc/meminfo' ? $meminfo : null));
}

beforeEach(function () {
    freezeTestClock();
    config(['yak.sandbox.warm_while_typing' => true, 'yak.threads.awake_cap' => 8, 'yak.threads.memory_floor_gb' => 8]);
    leaseHost();
    Queue::fake();
    $this->person = User::factory()->create();
    $this->repository = Repository::factory()->create(['slug' => 'acme/widgets', 'sandbox_snapshot' => 'yak-tpl-widgets/v3']);
    $this->ask = fn (string $holder = 'tab-1', ?Repository $repository = null): ?SandboxWarmup => app(WarmSandboxes::class)->request($this->person, $repository ?? $this->repository, $holder);
});

test('a first ask starts one sandbox with a 60 second lease and queues its end, and a renewal moves the end on', function () {
    $warmup = ($this->ask)();

    expect($warmup->state)->toBe(SandboxWarmupState::Starting)
        ->and($warmup->container)->toStartWith('yak-warm-')
        ->and($warmup->is_limited)->toBeFalse()
        ->and($warmup->thread_id)->toBeNull()
        ->and($warmup->lease_expires_at->timestamp)->toBe(now()->addSeconds(60)->timestamp);
    Queue::assertPushed(WarmSandboxJob::class, fn (WarmSandboxJob $job) => $job->warmupId === $warmup->id);
    Queue::assertPushed(ExpireWarmSandboxJob::class, fn (ExpireWarmSandboxJob $job) => $job->warmupId === $warmup->id
        && $job->delay->getTimestamp() === now()->addSeconds(61)->getTimestamp());

    $this->travel(20)->seconds();
    $renewed = ($this->ask)();

    expect($renewed->id)->toBe($warmup->id)
        ->and($renewed->lease_expires_at->timestamp)->toBe(now()->addSeconds(60)->timestamp);
    Queue::assertPushed(WarmSandboxJob::class, 1);
    Queue::assertPushed(ExpireWarmSandboxJob::class, 2);

    // The end that the first ask queued runs now and does nothing.
    $this->travel(41)->seconds();
    (new ExpireWarmSandboxJob($warmup->id))->handle(app(WarmSandboxes::class));
    expect($warmup->fresh())->not->toBeNull();

    $this->travel(20)->seconds();
    (new ExpireWarmSandboxJob($warmup->id))->handle(app(WarmSandboxes::class));
    expect($warmup->fresh())->toBeNull();
    Queue::assertPushed(DeleteWarmSandboxJob::class, fn (DeleteWarmSandboxJob $job) => $job->container === $warmup->container);
});

test('another repository, or a lease that ended, replaces the sandbox at once', function () {
    $first = ($this->ask)();
    $public = Repository::factory()->public()->create(['sandbox_snapshot' => 'yak-tpl-public/v1']);

    $second = ($this->ask)('tab-1', $public);

    expect($second->is_limited)->toBeTrue()
        ->and(SandboxWarmup::query()->pluck('id')->all())->toBe([$second->id]);
    Queue::assertPushed(DeleteWarmSandboxJob::class, fn (DeleteWarmSandboxJob $job) => $job->container === $first->container);

    $this->travel(61)->seconds();
    $third = ($this->ask)('tab-1', $public);

    expect(SandboxWarmup::query()->pluck('id')->all())->toBe([$third->id])
        ->and($third->id)->not->toBe($second->id);
});

test('a failed warm-up keeps its lease, so typing on does not start another one', function () {
    $failed = SandboxWarmup::factory()->create(['user_id' => $this->person->id, 'repository_id' => $this->repository->id, 'state' => SandboxWarmupState::Failed]);

    expect(($this->ask)()->id)->toBe($failed->id);
    Queue::assertNotPushed(WarmSandboxJob::class);
});

test('nothing starts for a repository or a host that cannot take it', function (Closure $change) {
    $repository = $change($this->repository) ?? $this->repository->fresh();

    expect(($this->ask)('tab-1', $repository))->toBeNull()
        ->and(SandboxWarmup::query()->count())->toBe(0);
})->with([
    'the toggle is off' => [fn () => config(['yak.sandbox.warm_while_typing' => false]) ?? null],
    'the sandboxes are not real' => [fn () => app()->instance(SandboxManager::class, new FakeSandboxManager) ? null : null],
    'still setting up' => [fn (Repository $repository) => $repository->update(['setup_status' => 'pending']) ? null : null],
    'stale template' => [fn (Repository $repository) => $repository->update(['sandbox_base_version' => 0]) ? null : null],
    'inactive' => [fn (Repository $repository) => $repository->update(['is_active' => false]) ? null : null],
    'with a data copy' => [fn (Repository $repository) => Dataset::factory()->create(['repository_id' => $repository->id, 'current_version_id' => 1]) ? null : null],
    'the workspace, even with a template' => [function () {
        $workspace = Repository::query()->where('slug', Repository::WORKSPACE_SLUG)->first() ?? Repository::factory()->workspace()->create();
        $workspace->update(['setup_status' => 'ready', 'sandbox_snapshot' => 'yak-tpl-workspace/v1', 'sandbox_base_version' => test()->repository->sandbox_base_version, 'is_active' => true]);

        return $workspace->fresh();
    }],
    'no template yet' => [fn (Repository $repository) => $repository->update(['sandbox_snapshot' => null]) ? null : null],
    'all but one place used' => [fn () => config(['yak.threads.awake_cap' => 1]) ?? null],
    'a thread waits for a place' => [fn () => Thread::factory()->create(['blocked_reason' => ThreadBlockReason::WaitingForSandbox]) ? null : null],
    'memory below the floor' => [fn () => leaseHost('1024')],
]);

test('each tab holds the sandbox on its own, and the lease lasts as long as the latest of them', function () {
    $warmup = ($this->ask)('tab-1');
    $this->travel(40)->seconds();
    ($this->ask)('tab-2');
    $this->travel(30)->seconds();

    app(WarmSandboxes::class)->expire($warmup->id);
    expect($warmup->fresh())->not->toBeNull();

    ($this->ask)('tab-1');
    app(WarmSandboxes::class)->release($this->person, 'tab-1');
    expect(array_keys($warmup->fresh()->holders))->toBe(['tab-2']);
    Queue::assertNotPushed(DeleteWarmSandboxJob::class);

    app(WarmSandboxes::class)->release($this->person, 'tab-2');
    expect($warmup->fresh())->toBeNull();
    Queue::assertPushed(DeleteWarmSandboxJob::class, fn (DeleteWarmSandboxJob $job) => $job->container === $warmup->container);
});

test('neither a release nor the end of a lease takes a claimed sandbox or the sandbox of another person', function () {
    $claimed = SandboxWarmup::factory()->expired()->create(['user_id' => $this->person->id, 'repository_id' => $this->repository->id, 'thread_id' => Thread::factory()->create()->id]);
    $someoneElses = SandboxWarmup::factory()->create(['repository_id' => $this->repository->id]);

    app(WarmSandboxes::class)->release($this->person, 'tab-1');
    app(WarmSandboxes::class)->expire($claimed->id);

    expect($claimed->fresh())->not->toBeNull()
        ->and($someoneElses->fresh())->not->toBeNull();
    Queue::assertNotPushed(DeleteWarmSandboxJob::class);
});

test('the web composer asks and releases, and hears why nothing starts', function () {
    $this->actingAs($this->person);
    $ask = fn (string $repo) => $this->postJson(route('sandbox-warmups.store'), ['repo' => $repo, 'holder' => 'tab-1']);

    $ask('acme/missing')->assertUnprocessable()->assertJsonValidationErrorFor('repo');
    Repository::factory()->create(['slug' => 'acme/retired', 'is_active' => false]);
    $ask('acme/retired')->assertUnprocessable()->assertJsonValidationErrorFor('repo');
    $ask('acme/widgets')->assertOk()->assertExactJson(['state' => 'starting']);
    $container = SandboxWarmup::query()->sole()->container;

    $this->post(route('sandbox-warmups.release'), ['holder' => 'tab-1'])->assertNoContent();
    expect(SandboxWarmup::query()->count())->toBe(0);
    Queue::assertPushed(DeleteWarmSandboxJob::class, fn (DeleteWarmSandboxJob $job) => $job->container === $container);

    config(['yak.threads.awake_cap' => 1]);
    $ask('acme/widgets')->assertExactJson(['state' => 'refused']);

    config(['yak.sandbox.warm_while_typing' => false]);
    $ask('acme/widgets')->assertExactJson(['state' => 'off']);
});

test('the app asks and releases with its device token, and nobody else can ask', function () {
    $body = ['repo' => 'acme/widgets', 'holder' => 'tab-1'];
    $this->postJson(route('sandbox-warmups.store'), $body)->assertUnauthorized();
    $this->postJson('/api/app/v1/sandbox-warmups', $body, ['X-Yak-Protocol' => '1'])->assertUnauthorized();
    expect(SandboxWarmup::query()->count())->toBe(0);

    [, $headers] = phoneWithHeaders(['user_id' => $this->person->id]);
    $this->postJson('/api/app/v1/sandbox-warmups', $body, $headers)->assertOk()->assertExactJson(['state' => 'starting']);
    expect(SandboxWarmup::query()->sole()->user_id)->toBe($this->person->id);

    $this->postJson('/api/app/v1/sandbox-warmups/release', ['holder' => 'tab-1'], $headers)->assertNoContent();
    expect(SandboxWarmup::query()->count())->toBe(0);
});

test('the thread a person starts claims their live warm sandbox of that repository', function () {
    $resolver = Mockery::mock(ClaudeAccountResolver::class);
    $resolver->shouldReceive('forNewThread')->andReturn(new ResolvedAccount(ClaudeAccount::factory()->create(), 'sonnet'));
    app()->instance(ClaudeAccountResolver::class, $resolver);
    $warm = fn (array $attributes = []) => SandboxWarmup::factory()->create(['user_id' => $this->person->id, 'repository_id' => $this->repository->id, ...$attributes]);
    $older = $warm();
    $mine = $warm();
    // Newer than the one to claim, so that each of them would win if its filter were gone.
    SandboxWarmup::factory()->expired()->create(['user_id' => $this->person->id, 'repository_id' => $this->repository->id]);
    $warm(['state' => SandboxWarmupState::Failed]);
    $claimed = $warm(['thread_id' => Thread::factory()->create()->id]);
    $someoneElses = SandboxWarmup::factory()->create(['repository_id' => $this->repository->id]);
    $otherRepository = SandboxWarmup::factory()->create(['user_id' => $this->person->id]);

    $thread = app(ThreadStarter::class)->start($this->person, 'acme/widgets', TaskMode::Fix, 'Fix the CSV export', null, null);

    expect(SandboxWarmup::query()->whereNotNull('thread_id')->pluck('thread_id', 'id')->all())->toEqual([$mine->id => $thread->id, $claimed->id => $claimed->thread_id]);
});

test('the sweep deletes ended leases, claims nobody adopted and containers nothing holds', function () {
    $mine = ['repository_id' => $this->repository->id];
    $alive = SandboxWarmup::factory()->create($mine);
    $expired = SandboxWarmup::factory()->expired()->create($mine);
    $abandoned = SandboxWarmup::factory()->create([...$mine, 'thread_id' => Thread::factory()->create()->id, 'updated_at' => now()->subMinutes(11)]);
    $waiting = SandboxWarmup::factory()->create([...$mine, 'thread_id' => Thread::factory()->create()->id, 'updated_at' => now()->subMinutes(9)]);
    $adopted = SandboxWarmup::factory()->create([...$mine, 'state' => SandboxWarmupState::Adopted, 'thread_id' => Thread::factory()->create()->id, 'updated_at' => now()->subMinutes(11)]);
    $measured = SandboxWarmup::factory()->create([...$mine, 'state' => SandboxWarmupState::Adopted, 'thread_id' => Thread::factory()->create()->id, 'updated_at' => now()->subHours(25)]);
    Thread::factory()->create(['sandbox_container' => 'yak-warm-adopted']);
    Process::fake(['*incus*list*' => Process::result("yak-warm-orphan\n{$alive->container}\nyak-warm-adopted\n"), '*incus*delete*' => Process::result()]);

    $this->artisan('yak:warm-sandboxes')->assertSuccessful();

    expect(SandboxWarmup::query()->orderBy('id')->pluck('id')->all())->toBe([$alive->id, $waiting->id, $adopted->id]);
    $deleted = fn (string $container) => fn (PendingProcess $process): bool => $process->command === ['incus', 'delete', $container, '--force'];
    Process::assertRan($deleted('yak-warm-orphan'));
    Process::assertDidntRun($deleted($alive->container));
    Process::assertDidntRun($deleted('yak-warm-adopted'));
    Queue::assertPushed(DeleteWarmSandboxJob::class, fn (DeleteWarmSandboxJob $job) => $job->container === $expired->container);
    Queue::assertPushed(DeleteWarmSandboxJob::class, fn (DeleteWarmSandboxJob $job) => $job->container === $abandoned->container);
    Queue::assertPushed(DeleteWarmSandboxJob::class, 2);

    $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'yak:warm-sandboxes'));
    expect($event?->repeatSeconds)->toBe(15);
});

test('a new ask never deletes the sandbox of another person or a claimed one', function () {
    $claimed = SandboxWarmup::factory()->create(['user_id' => $this->person->id, 'repository_id' => $this->repository->id, 'thread_id' => Thread::factory()->create()->id]);
    $someoneElses = SandboxWarmup::factory()->create(['repository_id' => $this->repository->id]);

    $mine = ($this->ask)();

    expect(SandboxWarmup::query()->orderBy('id')->pluck('id')->all())->toBe([$claimed->id, $someoneElses->id, $mine->id]);
    Queue::assertNotPushed(DeleteWarmSandboxJob::class);
});

test('threads on another server leave the room of the main server as it is', function () {
    config(['yak.threads.awake_cap' => 2]);
    Thread::factory()->count(2)->paused()->create(['sandbox_host' => 'runner-1']);

    expect(app(WarmSandboxes::class)->request($this->person, $this->repository, 'tab-1'))->not->toBeNull();
});
