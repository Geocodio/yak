<?php

use App\DataTransferObjects\HostReading;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\TemplateCopyStatus;
use App\Enums\ThreadVisibility;
use App\Jobs\Sandboxes\CopyTemplateToServerJob;
use App\Jobs\Sandboxes\DeleteTemplateCopyJob;
use App\Models\Repository;
use App\Models\SandboxServer;
use App\Models\SandboxTemplateCopy;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Remote\ActionRuns;
use App\Services\Sandboxes\SandboxPlacement;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Sandboxes\TemplateCopies;
use App\Services\Sandboxes\TemplateCopyQueue;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyProcessTimedOutException;
use Symfony\Component\Process\Process as SymfonyProcess;

beforeEach(function (): void {
    Process::preventStrayProcesses();
    $this->freezeSecond();
    config()->set([
        'yak.sandbox.one_shot_places' => 4,
        'yak.threads.memory_floor_gb' => 8,
        'yak.threads.pool_watermark_percent' => 80,
    ]);

    $this->readings = new ArrayObject;
    $this->partialMock(SandboxServers::class)->shouldReceive('reading')
        ->andReturnUsing(fn (string $server): ?HostReading => $this->readings[$server] ?? null);
    $this->repository = Repository::factory()->create(['slug' => 'app', 'sandbox_snapshot' => 'yak-tpl-app/ready-v1']);
});

function placementReading(float $load = 1.0, int $availableGb = 48, int $poolUsed = 10, int $cpuThreads = 10): HostReading
{
    return new HostReading(now()->getTimestamp(), 64 * 1024 ** 3, $availableGb * 1024 ** 3, $load, $cpuThreads, $poolUsed, 100);
}

/** A runner that answers and has a ready copy of the repository. */
function placementRunner(string $name, array $attributes = [], ?HostReading $reading = null): SandboxServer
{
    $repository = test()->repository;
    test()->readings[$name] = $reading ?? placementReading();

    SandboxTemplateCopy::factory()->ready()->create([
        'server' => $name,
        'repository_id' => $repository->id,
        'source' => 'yak-tpl-app/ready-v1',
        'version' => '1',
        'container' => TemplateCopies::containerName('yak-tpl-app', '1', $repository->id),
    ]);

    return SandboxServer::factory()->create(['name' => $name, ...$attributes]);
}

function placementTask(?string $host = null, TaskMode $mode = TaskMode::Review, TaskStatus $status = TaskStatus::Running): YakTask
{
    return YakTask::factory()->create(['mode' => $mode, 'status' => $status, 'sandbox_host' => $host, 'repo' => 'app']);
}

function placeReview(?YakTask $task = null): ?string
{
    return app(SandboxPlacement::class)->placeReview($task ?? placementTask(), test()->repository);
}

function placementIncusTimeout(): never
{
    $process = new SymfonyProcess(['incus']);
    $process->setTimeout(60);

    throw new ProcessTimedOutException(new SymfonyProcessTimedOutException($process, SymfonyProcessTimedOutException::TYPE_GENERAL), Process::result());
}

test('without a runner a review goes to the main server and the task says so', function (): void {
    $task = placementTask();

    expect(placeReview($task))->toBe('local')
        ->and($task->refresh()->sandbox_host)->toBe('local');
});

test('a ready runner takes the review', function (): void {
    placementRunner('runner-1');
    $task = placementTask();

    expect(placeReview($task))->toBe('runner-1')
        ->and($task->refresh()->sandbox_host)->toBe('runner-1');
});

test('a runner that may not take the review is passed over', function (Closure $spoil): void {
    $runner = placementRunner('runner-1');
    $task = placementTask();
    $spoil($runner, $task);

    expect(placeReview($task))->toBe('local');
})->with([
    'draining' => [fn (SandboxServer $runner) => $runner->update(['state' => 'draining'])],
    'takes no reviews' => [fn (SandboxServer $runner) => $runner->update(['accepts_reviews' => false])],
    'gives no answer' => [fn () => test()->readings->offsetUnset('runner-1')],
    'paused' => [fn () => app(SandboxServers::class)->pause('runner-1')],
    'avoided' => [fn (SandboxServer $runner, YakTask $task) => app(SandboxPlacement::class)->avoid($task, 'runner-1')],
    'its network is not in the settings yet' => [fn () => config(['yak.sandbox.networks' => 'runner-2=10.0.0.0/8'])],
    'no copy' => [fn () => SandboxTemplateCopy::query()->update(['status' => TemplateCopyStatus::Pending])],
    'at its limit' => [function (SandboxServer $runner): void {
        $runner->update(['review_cap' => 1]);
        placementTask('runner-1', TaskMode::Setup);
    }],
    'little memory' => [fn () => test()->readings['runner-1'] = placementReading(availableGb: 4)],
    'full disk' => [fn () => test()->readings['runner-1'] = placementReading(poolUsed: 90)],
]);

test('a pause ends by itself, and an avoided server stays avoided for as long as a review may wait', function (): void {
    placementRunner('runner-1');
    $task = placementTask();
    app(SandboxServers::class)->pause('runner-1');
    app(SandboxPlacement::class)->avoid($task, 'runner-1');

    $this->travel(6)->minutes();
    test()->readings['runner-1'] = placementReading();
    expect(app(SandboxServers::class)->isPaused('runner-1'))->toBeFalse()
        ->and(placeReview($task))->toBe('local')
        ->and(placeReview())->toBe('runner-1');

    $this->travel(24)->hours();
    test()->readings['runner-1'] = placementReading();
    expect(placeReview($task))->toBe('local');
});

test('the main server is never paused', function (): void {
    app(SandboxServers::class)->pause('local');

    expect(app(SandboxServers::class)->isPaused('local'))->toBeFalse();
});

test('the runner with the lowest score wins', function (array $first, array $second, int $onFirst, int $onSecond): void {
    placementRunner('runner-1', ['review_cap' => $first[0]], placementReading($first[1], $first[2]));
    placementRunner('runner-2', ['review_cap' => $second[0]], placementReading($second[1], $second[2]));

    foreach (['runner-1' => $onFirst, 'runner-2' => $onSecond] as $server => $count) {
        for ($i = 0; $i < $count; $i++) {
            placementTask($server);
        }
    }

    expect(placeReview())->toBe('runner-2');
})->with([
    // [review_cap, load on 10 threads, available of 64 GB]
    'share of its limit' => [[4, 1.0, 48], [8, 1.0, 48], 2, 2],
    'load' => [[null, 6.0, 48], [null, 3.0, 48], 0, 0],
    'memory' => [[null, 1.0, 16], [null, 1.0, 32], 0, 0],
    'the highest of the three counts' => [[null, 0.0, 16], [null, 7.0, 48], 0, 0],
]);

test('equal runners go by name', function (): void {
    placementRunner('runner-2');
    placementRunner('runner-1');

    expect(placeReview())->toBe('runner-1');
});

test('a reading without threads or memory does not break the choice', function (): void {
    config()->set('yak.threads.memory_floor_gb', 0);
    placementRunner('runner-1', reading: new HostReading(now()->getTimestamp(), 0, 0, 0.0, 0, null, null));

    expect(placeReview())->toBe('runner-1');
});

test('the fifth review on the main server gets no place', function (): void {
    foreach (range(1, 4) as $number) {
        expect(placeReview())->toBe('local');
    }

    $fifth = placementTask('runner-1');

    expect(placeReview($fifth))->toBeNull()
        ->and($fifth->refresh()->sandbox_host)->toBe('runner-1');
});

test('of six reviews that are claimed and not placed yet, exactly four get a place', function (): void {
    $tasks = collect(range(1, 6))->map(fn (): YakTask => placementTask());

    expect($tasks->map(fn (YakTask $task): ?string => placeReview($task))->all())
        ->toBe(['local', 'local', 'local', 'local', null, null]);
});

test('a burst spreads over runners without a limit', function (): void {
    placementRunner('runner-1');
    placementRunner('runner-2');

    // Memory use is 2 of 8 on both, so runner-1 is the choice until its count is higher than that.
    expect([placeReview(), placeReview(), placeReview(), placeReview()])->toBe(['runner-1', 'runner-1', 'runner-1', 'runner-2']);
});

test('counts running reviews and setups of the server, also hidden ones', function (): void {
    placementTask();
    placementTask('');
    placementTask('local');
    placementTask('local', TaskMode::Setup);
    placementTask('runner-1');
    placementTask('local', TaskMode::Fix);
    placementTask('local', status: TaskStatus::Pending);
    $own = placementTask('local');
    $private = Thread::factory()->create(['visibility' => ThreadVisibility::Private, 'owner_user_id' => User::factory()]);
    YakTask::query()->whereKey($own->id)->update(['thread_id' => $private->id]);
    $this->actingAs(User::factory()->create());

    expect(app(SandboxPlacement::class)->oneShotCount('local'))->toBe(3)
        ->and(app(SandboxPlacement::class)->oneShotCount('local', $own))->toBe(2)
        ->and(app(SandboxPlacement::class)->oneShotCount('runner-1'))->toBe(1);
});

test('a task does not count against itself', function (): void {
    config()->set('yak.sandbox.one_shot_places', 1);
    placementRunner('runner-1', ['review_cap' => 1]);

    expect(placeReview(placementTask('runner-1')))->toBe('runner-1');

    YakTask::query()->delete();
    SandboxServer::query()->delete();

    expect(placeReview(placementTask('local')))->toBe('local');
});

test('setups and reviews share the places of the main server', function (): void {
    config()->set('yak.sandbox.one_shot_places', 1);
    $setup = placementTask(mode: TaskMode::Setup);

    expect(app(SandboxPlacement::class)->placeSetup($setup))->toBeTrue()
        ->and($setup->refresh()->sandbox_host)->toBe('local')
        ->and(placeReview())->toBeNull();
});

test('a waiting setup gets the next free place before any review', function (): void {
    config()->set('yak.sandbox.one_shot_places', 1);
    $placement = app(SandboxPlacement::class);
    $running = placementTask('local');
    $setup = placementTask(mode: TaskMode::Setup, status: TaskStatus::Pending);

    expect($placement->placeSetup($setup))->toBeFalse();

    $running->delete();

    expect(placeReview(placementTask(status: TaskStatus::Pending)))->toBeNull()
        ->and($placement->placeSetup($setup))->toBeTrue()
        ->and(placeReview(placementTask(status: TaskStatus::Pending)))->toBe('local');
});

/** A setup that asked for a place while the only one was taken, which is free again afterwards. */
function refusedSetup(): YakTask
{
    config()->set('yak.sandbox.one_shot_places', 1);
    $running = placementTask('local');
    $setup = placementTask(mode: TaskMode::Setup, status: TaskStatus::Pending);
    expect(app(SandboxPlacement::class)->placeSetup($setup))->toBeFalse();
    $running->delete();

    return $setup;
}

function reviewThatAsks(): ?string
{
    return placeReview(placementTask(status: TaskStatus::Pending));
}

test('a waiting setup does not keep reviews off a runner', function (): void {
    refusedSetup();
    placementRunner('runner-1');

    expect(reviewThatAsks())->toBe('runner-1');
});

test('a setup keeps its turn for 30 minutes without asking, and each refusal renews it', function (): void {
    $setup = refusedSetup();

    $this->travel(10)->minutes();
    expect(reviewThatAsks())->toBeNull();

    $running = placementTask('local');
    $this->travel(15)->minutes();
    app(SandboxPlacement::class)->placeSetup($setup);
    $running->delete();

    $this->travel(29)->minutes();
    expect(reviewThatAsks())->toBeNull();

    $this->travel(2)->minutes();
    expect(reviewThatAsks())->toBe('local');
});

test('the mark of one setup ends while another one keeps asking', function (): void {
    refusedSetup();
    $this->travel(20)->minutes();
    $second = refusedSetup();
    $this->travel(15)->minutes();
    $second->forceFill(['status' => TaskStatus::Cancelled])->saveQuietly();

    expect(reviewThatAsks())->toBe('local');
});

test('a setup that two other setups hold back keeps no place free', function (): void {
    refusedSetup();
    config()->set('yak.sandbox.one_shot_places', 4);
    $first = placementTask('local', TaskMode::Setup);
    $first->forceFill(['repo' => 'first'])->saveQuietly();
    expect(reviewThatAsks())->toBeNull();

    $second = placementTask(null, TaskMode::Setup);
    $second->forceFill(['repo' => 'second'])->saveQuietly();
    expect(reviewThatAsks())->toBeNull();

    $second->forceFill(['sandbox_host' => 'local'])->saveQuietly();
    expect(reviewThatAsks())->toBe('local');

    $second->delete();
    expect(reviewThatAsks())->toBeNull();
});

test('a claimed setup without a place keeps its turn', function (): void {
    refusedSetup()->forceFill(['status' => TaskStatus::Running])->saveQuietly();
    config()->set('yak.sandbox.one_shot_places', 4);

    expect(reviewThatAsks())->toBeNull();
});

test('a setup that no longer waits blocks nobody', function (TaskStatus $status, ?string $host): void {
    refusedSetup()->forceFill(['status' => $status, 'sandbox_host' => $host])->saveQuietly();
    config()->set('yak.sandbox.one_shot_places', 4);

    expect(reviewThatAsks())->toBe('local');
})->with([
    'cancelled' => [TaskStatus::Cancelled, null],
    'failed' => [TaskStatus::Failed, null],
    'placed' => [TaskStatus::Running, 'local'],
]);

test('a setup that gets a place leaves the mark of another setup', function (): void {
    $first = refusedSetup();
    $second = refusedSetup();

    expect(app(SandboxPlacement::class)->placeSetup($first))->toBeTrue()
        ->and(reviewThatAsks())->toBeNull()
        ->and(app(SandboxPlacement::class)->placeSetup($second))->toBeTrue()
        ->and(reviewThatAsks())->toBe('local');
});

test('a lock that stays taken means no place now', function (): void {
    Cache::lock('sandbox-places', 60)->get();
    Sleep::fake(syncWithCarbon: true);

    expect(placeReview())->toBeNull()
        ->and(app(SandboxPlacement::class)->placeSetup(placementTask(mode: TaskMode::Setup)))->toBeFalse();
});

test('a paused server gets neither copies nor deletes', function (): void {
    Queue::fake();
    config()->set('yak.sandbox.servers', 'runner-1');
    placementRunner('runner-1');
    SandboxTemplateCopy::query()->update(['status' => TemplateCopyStatus::Deleting]);
    app(SandboxServers::class)->pause('runner-1');

    app(TemplateCopyQueue::class)->copiesEverywhere();
    app(TemplateCopyQueue::class)->deletesEverywhere();

    Queue::assertNothingPushed();
    expect(SandboxTemplateCopy::query()->count())->toBe(1);
});

test('a copy job of a paused server runs nothing and counts no attempt', function (): void {
    Process::fake();
    placementRunner('runner-1');
    $copy = SandboxTemplateCopy::query()->sole();
    $copy->update(['status' => TemplateCopyStatus::Pending]);
    $run = ActionRuns::start($copy, 'template-copy');
    app(SandboxServers::class)->pause('runner-1');

    app()->call([new CopyTemplateToServerJob($copy->id, $run->id), 'handle']);

    expect($copy->refresh()->status)->toBe(TemplateCopyStatus::Pending)
        ->and($copy->attempts)->toBe(0)
        ->and($run->refresh()->message)->toBe('runner-1 gives no answer.');

    Repository::query()->whereKey($this->repository->id)->update(['is_active' => false]);
    app()->call([new CopyTemplateToServerJob($copy->id), 'handle']);

    $copy->refresh();
    app()->call([new DeleteTemplateCopyJob($copy->id), 'handle']);

    Process::assertNothingRan();
    expect($copy->status)->toBe(TemplateCopyStatus::Deleting);
});

test('a transfer that reaches its time limit pauses the server', function (TemplateCopyStatus $status, string $job): void {
    Process::fake(fn () => placementIncusTimeout());
    placementRunner('runner-1');
    $copy = SandboxTemplateCopy::query()->sole();
    $copy->update(['status' => $status]);

    rescue(fn () => app()->call([new $job($copy->id), 'handle']), report: false);

    expect(app(SandboxServers::class)->isPaused('runner-1'))->toBeTrue();
})->with([
    'copy' => [TemplateCopyStatus::Pending, CopyTemplateToServerJob::class],
    'delete' => [TemplateCopyStatus::Deleting, DeleteTemplateCopyJob::class],
]);

test('a delete that was too slow does not pause its server again when the pause ends', function (): void {
    Queue::fake();
    Process::fake(fn () => placementIncusTimeout());
    config()->set('yak.sandbox.servers', 'runner-1');
    placementRunner('runner-1');
    $copy = SandboxTemplateCopy::query()->sole();
    $copy->update(['status' => TemplateCopyStatus::Deleting]);
    $job = new DeleteTemplateCopyJob($copy->id);

    try {
        app()->call([$job, 'handle']);
    } catch (ProcessTimedOutException $exception) {
        $job->failed($exception);
    }

    $this->travel(6)->minutes();
    test()->readings['runner-1'] = placementReading();
    app(TemplateCopyQueue::class)->deletesEverywhere();

    expect(app(SandboxServers::class)->isPaused('runner-1'))->toBeFalse();
    Queue::assertNotPushed(DeleteTemplateCopyJob::class);

    $this->travel(55)->minutes();
    test()->readings['runner-1'] = placementReading();
    app(TemplateCopyQueue::class)->deletesEverywhere();

    Queue::assertPushed(DeleteTemplateCopyJob::class, 1);
});
