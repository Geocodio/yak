<?php

use App\Channels\GitHub\AppService;
use App\DataTransferObjects\ResolvedAccount;
use App\Enums\EvictionReason;
use App\Enums\SandboxWarmupState;
use App\Enums\TaskMode;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSandboxState;
use App\Jobs\Threads\DeleteWarmSandboxJob;
use App\Jobs\Threads\ExpireWarmSandboxJob;
use App\Jobs\Threads\WarmSandboxJob;
use App\Models\ClaudeAccount;
use App\Models\Dataset;
use App\Models\Repository;
use App\Models\SandboxWarmup;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\IncusSandboxManager;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\SandboxCapacity;
use App\Services\Threads\SandboxRestorer;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadStarter;
use App\Services\Threads\WarmSandboxes;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\ExpectationFailedException;

/** Binds the real Incus manager with a host that has memory to spare; every Incus call is faked by the test. */
function bindWarmHost(string $memAvailableKb = '67108864'): IncusThreadSandboxManager
{
    $meminfo = "MemTotal:       134217728 kB\nMemAvailable:   {$memAvailableKb} kB\n";
    $manager = new IncusThreadSandboxManager(app(IncusSandboxManager::class), app(SandboxServers::class), fn (string $path): ?string => $path === '/proc/meminfo' ? $meminfo : null);
    app()->instance(SandboxManager::class, $manager);

    return $manager;
}

function warmCommandRan(string $needle): bool
{
    try {
        Process::assertRan(fn (PendingProcess $process) => str_contains(is_array($process->command) ? implode(' ', $process->command) : $process->command, $needle));

        return true;
    } catch (ExpectationFailedException) {
        return false;
    }
}

beforeEach(function () {
    config(['yak.sandbox.warm_while_typing' => true, 'yak.threads.awake_cap' => 8, 'yak.threads.memory_floor_gb' => 8]);
    bindWarmHost();
    Queue::fake();
    $this->person = User::factory()->create();
    $this->repository = Repository::factory()->create(['slug' => 'acme/widgets', 'sandbox_snapshot' => 'yak-tpl-widgets/v3']);
});

describe('asking for a warm sandbox', function () {
    test('a pause in typing starts one with a 60 second lease, and nothing of a thread', function () {
        $this->freezeTime();
        $warmup = app(WarmSandboxes::class)->request($this->person, $this->repository, 'tab-1');

        expect($warmup->state)->toBe(SandboxWarmupState::Starting)
            ->and($warmup->container)->toStartWith('yak-warm-')
            ->and($warmup->is_limited)->toBeFalse()
            ->and($warmup->thread_id)->toBeNull()
            ->and($warmup->lease_expires_at->timestamp)->toBe(now()->addSeconds(60)->timestamp);
        Queue::assertPushed(WarmSandboxJob::class, fn (WarmSandboxJob $job) => $job->warmupId === $warmup->id);
    });

    test('two tabs of one person share one sandbox, and each ask renews the lease', function () {
        $first = app(WarmSandboxes::class)->request($this->person, $this->repository, 'tab-1');
        $this->travel(30)->seconds();
        $second = app(WarmSandboxes::class)->request($this->person, $this->repository, 'tab-1');

        expect($second->id)->toBe($first->id)
            ->and(SandboxWarmup::query()->count())->toBe(1)
            ->and($second->fresh()->lease_expires_at->timestamp)->toBe(now()->addSeconds(60)->timestamp);
        Queue::assertPushed(WarmSandboxJob::class, 1);
    });

    test('another repository replaces the sandbox, and the old one is deleted at once', function () {
        $old = app(WarmSandboxes::class)->request($this->person, $this->repository, 'tab-1');
        $other = Repository::factory()->create(['slug' => 'acme/api']);

        $new = app(WarmSandboxes::class)->request($this->person, $other, 'tab-1');

        expect(SandboxWarmup::query()->pluck('id')->all())->toBe([$new->id]);
        Queue::assertPushed(DeleteWarmSandboxJob::class, fn (DeleteWarmSandboxJob $job) => $job->container === $old->container);
    });

    test('a failed warm-up keeps its lease, so typing on does not start another one', function () {
        $failed = SandboxWarmup::factory()->create(['user_id' => $this->person->id, 'repository_id' => $this->repository->id, 'state' => SandboxWarmupState::Failed]);

        expect(app(WarmSandboxes::class)->request($this->person, $this->repository, 'tab-1')->id)->toBe($failed->id);
        Queue::assertNotPushed(WarmSandboxJob::class);
    });

    test('a public repository gets the limits of a public repo thread', function () {
        $public = Repository::factory()->public()->create();

        expect(app(WarmSandboxes::class)->request($this->person, $public, 'tab-1')->is_limited)->toBeTrue();
    });

    test('nothing starts when the toggle is off or the sandboxes are not real', function () {
        config(['yak.sandbox.warm_while_typing' => false]);
        expect(app(WarmSandboxes::class)->request($this->person, $this->repository, 'tab-1'))->toBeNull();

        config(['yak.sandbox.warm_while_typing' => true]);
        app()->instance(SandboxManager::class, new FakeSandboxManager);
        expect(app(WarmSandboxes::class)->request($this->person, $this->repository, 'tab-1'))->toBeNull();
        Queue::assertNotPushed(WarmSandboxJob::class);
    });

    test('a repository that cannot take a thread now gets none', function (Closure $change) {
        $change($this->repository);

        expect(app(WarmSandboxes::class)->request($this->person, $this->repository->fresh(), 'tab-1'))->toBeNull();
    })->with([
        'still setting up' => [fn (Repository $repository) => $repository->update(['setup_status' => 'pending'])],
        'stale template' => [fn (Repository $repository) => $repository->update(['sandbox_base_version' => 0])],
        'inactive' => [fn (Repository $repository) => $repository->update(['is_active' => false])],
        'with a data copy' => [fn (Repository $repository) => Dataset::factory()->create(['repository_id' => $repository->id, 'current_version_id' => 1])],
    ]);

    test('the workspace gets none: a thread there has no repository to copy', function () {
        $workspace = Repository::query()->where('slug', Repository::WORKSPACE_SLUG)->first() ?? Repository::factory()->workspace()->create();

        expect(app(WarmSandboxes::class)->request($this->person, $workspace, 'tab-1'))->toBeNull();
        Queue::assertNotPushed(WarmSandboxJob::class);
    });

    test('two tabs hold the sandbox each on their own: closing one leaves it to the other', function () {
        $warmup = app(WarmSandboxes::class)->request($this->person, $this->repository, 'tab-1');
        app(WarmSandboxes::class)->request($this->person, $this->repository, 'tab-2');

        app(WarmSandboxes::class)->release($this->person, 'tab-1');

        expect($warmup->fresh())->not->toBeNull()
            ->and(array_keys($warmup->fresh()->holders))->toBe(['tab-2']);
        Queue::assertNotPushed(DeleteWarmSandboxJob::class);

        app(WarmSandboxes::class)->release($this->person, 'tab-2');

        expect($warmup->fresh())->toBeNull();
        Queue::assertPushed(DeleteWarmSandboxJob::class, fn (DeleteWarmSandboxJob $job) => $job->container === $warmup->container);
    });

    test('the lease lasts as long as the latest holder renewed', function () {
        $warmup = app(WarmSandboxes::class)->request($this->person, $this->repository, 'tab-1');
        $this->travel(40)->seconds();
        app(WarmSandboxes::class)->request($this->person, $this->repository, 'tab-2');
        $this->travel(30)->seconds();

        app(WarmSandboxes::class)->expire($warmup->id);

        expect($warmup->fresh())->not->toBeNull();
    });

    test('a warm sandbox never takes the place of a thread', function (Closure $busy) {
        $busy();

        expect(app(WarmSandboxes::class)->request($this->person, $this->repository, 'tab-1'))->toBeNull();
    })->with([
        'all but one place used' => [fn () => config(['yak.threads.awake_cap' => 1])],
        'a thread waits for a place' => [fn () => Thread::factory()->create(['blocked_reason' => ThreadBlockReason::WaitingForSandbox])],
        'memory below the floor' => [fn () => bindWarmHost('1024')],
    ]);

    test('threads on another server leave the room of the main server as it is', function () {
        config(['yak.threads.awake_cap' => 2]);
        Thread::factory()->count(2)->paused()->create(['sandbox_host' => 'runner-1']);

        expect(app(WarmSandboxes::class)->request($this->person, $this->repository, 'tab-1'))->not->toBeNull();
    });
});

describe('the composer endpoints', function () {
    test('the web composer asks, renews and releases', function () {
        $this->actingAs($this->person)->postJson(route('sandbox-warmups.store'), ['repo' => 'acme/widgets', 'holder' => 'tab-1'])->assertOk()->assertExactJson(['state' => 'starting']);
        $container = SandboxWarmup::query()->sole()->container;

        $this->actingAs($this->person)->post(route('sandbox-warmups.release'), ['holder' => 'tab-1'])->assertNoContent();

        expect(SandboxWarmup::query()->count())->toBe(0);
        Queue::assertPushed(DeleteWarmSandboxJob::class, fn (DeleteWarmSandboxJob $job) => $job->container === $container);
    });

    test('it answers off when the toggle is off, refused when there is no room, and rejects an unknown repository', function () {
        $this->actingAs($this->person)->postJson(route('sandbox-warmups.store'), ['repo' => 'acme/missing', 'holder' => 'tab-1'])->assertUnprocessable();

        config(['yak.threads.awake_cap' => 1]);
        $this->actingAs($this->person)->postJson(route('sandbox-warmups.store'), ['repo' => 'acme/widgets', 'holder' => 'tab-1'])->assertExactJson(['state' => 'refused']);

        config(['yak.sandbox.warm_while_typing' => false]);
        $this->actingAs($this->person)->postJson(route('sandbox-warmups.store'), ['repo' => 'acme/widgets', 'holder' => 'tab-1'])->assertExactJson(['state' => 'off']);
    });

    test('the app asks and releases with its device token', function () {
        [$device, $headers] = phoneWithHeaders(['user_id' => $this->person->id]);

        $this->postJson('/api/app/v1/sandbox-warmups', ['repo' => 'acme/widgets', 'holder' => 'tab-1'], $headers)->assertOk()->assertExactJson(['state' => 'starting']);
        expect(SandboxWarmup::query()->sole()->user_id)->toBe($this->person->id);

        $this->postJson('/api/app/v1/sandbox-warmups/release', ['holder' => 'tab-1'], $headers)->assertNoContent();
        expect(SandboxWarmup::query()->count())->toBe(0);
    });

    test('a release never takes a sandbox that a started thread claimed', function () {
        $claimed = SandboxWarmup::factory()->create(['user_id' => $this->person->id, 'repository_id' => $this->repository->id, 'thread_id' => Thread::factory()->create()->id]);

        $this->actingAs($this->person)->post(route('sandbox-warmups.release'), ['holder' => 'tab-1'])->assertNoContent();

        expect($claimed->fresh())->not->toBeNull();
        Queue::assertNotPushed(DeleteWarmSandboxJob::class);
    });
});

describe('warming the container', function () {
    test('it copies the current template, starts it and fetches with a read token on stdin only', function () {
        config(['yak.channels.github.installation_id' => 42]);
        $github = Mockery::mock(AppService::class);
        $github->shouldReceive('getScopedInstallationToken')->once()->with(42, ['widgets'], ['contents' => 'read', 'metadata' => 'read'])->andReturn('ghs_readonly');
        $github->shouldReceive('revokeInstallationToken')->once()->with('ghs_readonly');
        app()->instance(AppService::class, $github);
        Process::fake();
        $warmup = SandboxWarmup::factory()->starting()->create(['user_id' => $this->person->id, 'repository_id' => $this->repository->id]);

        app(WarmSandboxes::class)->prepare($warmup->id);

        expect($warmup->fresh()->state)->toBe(SandboxWarmupState::Ready)
            ->and($warmup->fresh()->template_source)->toBe('yak-tpl-widgets/v3')
            ->and(warmCommandRan("incus copy yak-tpl-widgets/v3 {$warmup->container}"))->toBeTrue()
            ->and(warmCommandRan("incus start {$warmup->container}"))->toBeTrue()
            ->and(warmCommandRan('ssh-keygen -A'))->toBeTrue()
            ->and(warmCommandRan('ghs_readonly'))->toBeFalse()
            ->and(warmCommandRan('mcp-config.json'))->toBeFalse()
            ->and(warmCommandRan('.yak-thread.env'))->toBeFalse()
            ->and(warmCommandRan('git-token'))->toBeFalse();
        Process::assertRan(fn (PendingProcess $process) => str_contains(implode(' ', (array) $process->command), 'fetch --quiet origin "$1" sh main') && $process->input === "ghs_readonly\n");
    });

    test('a public repository loses the shared credentials before it starts, and fetches without a token', function () {
        $github = Mockery::mock(AppService::class);
        $github->shouldNotReceive('getScopedInstallationToken');
        app()->instance(AppService::class, $github);
        config(['yak.channels.github.installation_id' => 42]);
        Process::fake();
        $public = Repository::factory()->public()->create();
        $warmup = SandboxWarmup::factory()->starting()->create(['user_id' => $this->person->id, 'repository_id' => $public->id, 'is_limited' => true]);

        app(WarmSandboxes::class)->prepare($warmup->id);

        expect($warmup->fresh()->state)->toBe(SandboxWarmupState::Ready)
            ->and(warmCommandRan("incus file delete {$warmup->container}/home/yak/mcp-config.json"))->toBeTrue();
    });

    test('a failed start marks the warm-up failed and deletes the container', function () {
        Process::fake(['*incus*start*' => Process::result('', 'boom', 1), '*' => Process::result()]);
        $warmup = SandboxWarmup::factory()->starting()->create(['user_id' => $this->person->id, 'repository_id' => $this->repository->id]);

        app(WarmSandboxes::class)->prepare($warmup->id);

        expect($warmup->fresh()->state)->toBe(SandboxWarmupState::Failed)
            ->and(warmCommandRan("incus delete {$warmup->container} --force"))->toBeTrue();
    });

    test('a warm-up released while its container was being made deletes the container', function () {
        $warmup = SandboxWarmup::factory()->starting()->create(['user_id' => $this->person->id, 'repository_id' => $this->repository->id]);
        Process::fake(['*incus*start*' => function () {
            app(WarmSandboxes::class)->release($this->person, 'tab-1');

            return Process::result();
        }, '*' => Process::result()]);

        app(WarmSandboxes::class)->prepare($warmup->id);

        expect(SandboxWarmup::query()->count())->toBe(0)
            ->and(warmCommandRan("incus delete {$warmup->container} --force"))->toBeTrue()
            ->and(warmCommandRan('fetch'))->toBeFalse();
    });
});

describe('the sweep', function () {
    test('it deletes leases that ended, claims no thread adopted, and containers nothing holds', function () {
        $alive = SandboxWarmup::factory()->create(['user_id' => $this->person->id, 'repository_id' => $this->repository->id]);
        $expired = SandboxWarmup::factory()->expired()->create(['repository_id' => $this->repository->id]);
        $abandoned = SandboxWarmup::factory()->create(['repository_id' => $this->repository->id, 'thread_id' => Thread::factory()->create()->id, 'updated_at' => now()->subMinutes(11)]);
        $adoptedBy = Thread::factory()->create(['sandbox_container' => 'yak-warm-adopted']);
        Process::fake(['*incus*list*' => Process::result("yak-warm-orphan\n{$alive->container}\nyak-warm-adopted\n"), '*' => Process::result()]);

        $this->artisan('yak:warm-sandboxes')->assertSuccessful();

        expect(SandboxWarmup::query()->pluck('id')->all())->toBe([$alive->id])
            ->and(warmCommandRan('incus delete yak-warm-orphan --force'))->toBeTrue()
            ->and(warmCommandRan("incus delete {$alive->container}"))->toBeFalse()
            ->and(warmCommandRan('incus delete yak-warm-adopted'))->toBeFalse()
            ->and($adoptedBy->fresh()->sandbox_container)->toBe('yak-warm-adopted');
        Queue::assertPushed(DeleteWarmSandboxJob::class, fn (DeleteWarmSandboxJob $job) => $job->container === $expired->container);
        Queue::assertPushed(DeleteWarmSandboxJob::class, fn (DeleteWarmSandboxJob $job) => $job->container === $abandoned->container);
    });

    test('every ask queues the end of its lease one second after it, so nobody needs the scheduler', function () {
        $this->freezeTime();
        $warmup = app(WarmSandboxes::class)->request($this->person, $this->repository, 'tab-1');

        Queue::assertPushed(ExpireWarmSandboxJob::class, fn (ExpireWarmSandboxJob $job) => $job->warmupId === $warmup->id
            && $job->delay->getTimestamp() === now()->addSeconds(61)->getTimestamp());
    });

    test('a person who walks away loses the sandbox when the queued end of the lease runs', function () {
        $warmup = app(WarmSandboxes::class)->request($this->person, $this->repository, 'tab-1');

        $this->travel(61)->seconds();
        (new ExpireWarmSandboxJob($warmup->id))->handle(app(WarmSandboxes::class));

        expect($warmup->fresh())->toBeNull();
        Queue::assertPushed(DeleteWarmSandboxJob::class, fn (DeleteWarmSandboxJob $job) => $job->container === $warmup->container);
    });

    test('a renewal makes the end queued by the ask before it a no-op', function () {
        $warmup = app(WarmSandboxes::class)->request($this->person, $this->repository, 'tab-1');
        $this->travel(20)->seconds();
        app(WarmSandboxes::class)->request($this->person, $this->repository, 'tab-1');
        $this->travel(41)->seconds();

        (new ExpireWarmSandboxJob($warmup->id))->handle(app(WarmSandboxes::class));

        expect($warmup->fresh())->not->toBeNull();
        Queue::assertPushed(ExpireWarmSandboxJob::class, 2);
    });

    test('the queued end never takes a sandbox a thread claimed', function () {
        $claimed = SandboxWarmup::factory()->expired()->create(['user_id' => $this->person->id, 'repository_id' => $this->repository->id, 'thread_id' => Thread::factory()->create()->id]);

        app(WarmSandboxes::class)->expire($claimed->id);

        expect($claimed->fresh())->not->toBeNull();
    });

    test('a person who walks away loses the sandbox within one sweep after 60 seconds', function () {
        $this->freezeTime();
        Process::fake(['*incus*list*' => Process::result(''), '*' => Process::result()]);
        app(WarmSandboxes::class)->request($this->person, $this->repository, 'tab-1');

        $this->travel(59)->seconds();
        app(WarmSandboxes::class)->sweep();
        expect(SandboxWarmup::query()->count())->toBe(1);

        $this->travel(2)->seconds();
        app(WarmSandboxes::class)->sweep();
        expect(SandboxWarmup::query()->count())->toBe(0);
    });

    test('a person who comes back after the lease ended gets a new sandbox', function () {
        $first = app(WarmSandboxes::class)->request($this->person, $this->repository, 'tab-1');
        $this->travel(61)->seconds();

        $second = app(WarmSandboxes::class)->request($this->person, $this->repository, 'tab-1');

        expect($second->id)->not->toBe($first->id)
            ->and(SandboxWarmup::query()->pluck('id')->all())->toBe([$second->id]);
    });

    test('it runs every fifteen seconds', function () {
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'yak:warm-sandboxes'));

        expect($event)->not->toBeNull()
            ->and($event->repeatSeconds)->toBe(15);
    });
});

describe('a thread taking the sandbox', function () {
    test('the thread the person starts claims their warm sandbox for that repository', function () {
        $resolver = Mockery::mock(ClaudeAccountResolver::class);
        $resolver->shouldReceive('forNewThread')->andReturn(new ResolvedAccount(ClaudeAccount::factory()->create(), 'sonnet'));
        app()->instance(ClaudeAccountResolver::class, $resolver);
        $mine = SandboxWarmup::factory()->create(['user_id' => $this->person->id, 'repository_id' => $this->repository->id]);
        $otherRepository = SandboxWarmup::factory()->create(['user_id' => $this->person->id]);

        $thread = app(ThreadStarter::class)->start($this->person, 'acme/widgets', TaskMode::Fix, 'Fix the CSV export', null, null);

        expect($mine->fresh()->thread_id)->toBe($thread->id)
            ->and($otherRepository->fresh()->thread_id)->toBeNull();
    });

    test('an ended lease or another person is never claimed', function () {
        $thread = Thread::factory()->create(['repo' => 'acme/widgets']);
        $expired = SandboxWarmup::factory()->expired()->create(['user_id' => $this->person->id, 'repository_id' => $this->repository->id]);
        $someoneElses = SandboxWarmup::factory()->create(['repository_id' => $this->repository->id]);

        app(WarmSandboxes::class)->claimFor($thread, $this->person);

        expect($expired->fresh()->thread_id)->toBeNull()
            ->and($someoneElses->fresh()->thread_id)->toBeNull();
    });

    test('the first sandbox of the thread is the warm container, with what a thread start gives it', function () {
        Process::fake();
        $thread = Thread::factory()->create(['repo' => 'acme/widgets']);
        $warmup = SandboxWarmup::factory()->create(['user_id' => $this->person->id, 'repository_id' => $this->repository->id, 'thread_id' => $thread->id, 'template_source' => 'yak-tpl-widgets/v3']);

        expect(app(WarmSandboxes::class)->adopt($thread))->toBeTrue()
            ->and($thread->fresh()->sandbox_container)->toBe($warmup->container)
            ->and($warmup->fresh()->state)->toBe(SandboxWarmupState::Adopted)
            ->and(warmCommandRan('incus copy'))->toBeFalse()
            ->and(warmCommandRan('cat > ~/.yak-thread.env'))->toBeTrue();

        $run = TaskRun::factory()->create();
        app(WarmSandboxes::class)->recordAdoption($thread, $run);

        expect($run->fresh()->warm_sandbox_adopted)->toBeTrue()
            ->and(SandboxWarmup::query()->count())->toBe(0);
    });

    test('a thread sent before its sandbox is ready waits for it instead of making a second one', function () {
        Process::fake();
        Sleep::fake();
        $thread = Thread::factory()->create(['repo' => 'acme/widgets']);
        $warmup = SandboxWarmup::factory()->starting()->create(['user_id' => $this->person->id, 'repository_id' => $this->repository->id, 'thread_id' => $thread->id, 'template_source' => 'yak-tpl-widgets/v3']);
        Sleep::whenFakingSleep(fn () => $warmup->update(['state' => SandboxWarmupState::Ready]));

        expect(app(WarmSandboxes::class)->adopt($thread))->toBeTrue()
            ->and($thread->fresh()->sandbox_container)->toBe($warmup->container);
        Sleep::assertSleptTimes(1);
    });

    test('a warm sandbox the thread cannot use is deleted and the thread makes its own', function (Closure $change) {
        Sleep::fake(syncWithCarbon: true);
        Process::fake();
        $thread = Thread::factory()->create(['repo' => 'acme/widgets']);
        $warmup = SandboxWarmup::factory()->create(['user_id' => $this->person->id, 'repository_id' => $this->repository->id, 'thread_id' => $thread->id, 'template_source' => 'yak-tpl-widgets/v3']);
        $change($warmup, $this->repository, $thread);

        expect(app(WarmSandboxes::class)->adopt($thread))->toBeFalse()
            ->and($thread->fresh()->sandbox_container)->toBeNull()
            ->and(SandboxWarmup::query()->count())->toBe(0);
        Queue::assertPushed(DeleteWarmSandboxJob::class, fn (DeleteWarmSandboxJob $job) => $job->container === $warmup->container);
    })->with([
        'the template changed' => [fn (SandboxWarmup $warmup, Repository $repository) => $repository->update(['sandbox_snapshot' => 'yak-tpl-widgets/v4'])],
        'it was warmed under other public repo limits' => [fn (SandboxWarmup $warmup) => $warmup->update(['is_limited' => true])],
        'the warm-up failed' => [fn (SandboxWarmup $warmup) => $warmup->update(['state' => SandboxWarmupState::Failed])],
        'it is still starting after 45 seconds' => [fn (SandboxWarmup $warmup) => $warmup->update(['state' => SandboxWarmupState::Starting])],
    ]);

    test('a failure while adopting gives the container up and leaves the thread to make its own', function () {
        $thread = Thread::factory()->create(['repo' => 'acme/widgets']);
        $warmup = SandboxWarmup::factory()->create(['user_id' => $this->person->id, 'repository_id' => $this->repository->id, 'thread_id' => $thread->id, 'template_source' => 'yak-tpl-widgets/v3']);
        Process::fake();
        $incus = Mockery::mock(IncusThreadSandboxManager::class)->makePartial();
        $incus->shouldReceive('adoptWarm')->andThrow(new RuntimeException('incus went away'));
        app()->instance(SandboxManager::class, $incus);

        expect(app(WarmSandboxes::class)->adopt($thread))->toBeFalse()
            ->and($thread->fresh()->sandbox_container)->toBeNull()
            ->and(SandboxWarmup::query()->count())->toBe(0);
        Queue::assertPushed(DeleteWarmSandboxJob::class, fn (DeleteWarmSandboxJob $job) => $job->container === $warmup->container);
    });

    test('the sandbox restore of a new thread adopts the warm container and creates none', function () {
        Process::fake();
        $thread = Thread::factory()->create(['repo' => 'acme/widgets', 'sandbox_state' => ThreadSandboxState::None]);
        $warmup = SandboxWarmup::factory()->create(['user_id' => $this->person->id, 'repository_id' => $this->repository->id, 'thread_id' => $thread->id, 'template_source' => 'yak-tpl-widgets/v3']);

        expect(app(SandboxRestorer::class)->restore($thread))->toBeTrue()
            ->and($thread->fresh()->sandbox_container)->toBe($warmup->container)
            ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
            ->and(warmCommandRan('incus copy'))->toBeFalse()
            ->and(warmCommandRan("incus start {$warmup->container}"))->toBeFalse();
    });
});

describe('capacity', function () {
    test('a thread that needs the memory deletes a warm sandbox before it stops a paused thread', function () {
        Process::fake();
        bindWarmHost('1024');
        $warmup = SandboxWarmup::factory()->create(['user_id' => $this->person->id, 'repository_id' => $this->repository->id]);
        $thread = Thread::factory()->create(['repo' => 'acme/widgets']);

        expect(app(SandboxCapacity::class)->needsEviction($thread))->toBe(EvictionReason::MemoryFloor);
        app(ThreadSandbox::class)->takePlace($thread);

        expect(SandboxWarmup::query()->count())->toBe(0)
            ->and(warmCommandRan("incus delete {$warmup->container} --force"))->toBeTrue();
    });

    test('a claimed warm sandbox is never evicted', function () {
        $claimed = SandboxWarmup::factory()->create(['repository_id' => $this->repository->id, 'thread_id' => Thread::factory()->create()->id]);

        expect(app(WarmSandboxes::class)->evictOne())->toBeFalse()
            ->and($claimed->fresh())->not->toBeNull();
    });
});
