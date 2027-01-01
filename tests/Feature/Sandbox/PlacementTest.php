<?php

use App\DataTransferObjects\HostReading;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\TemplateCopyStatus;
use App\Enums\ThreadVisibility;
use App\Models\Repository;
use App\Models\SandboxServer;
use App\Models\SandboxTemplateCopy;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Sandboxes\SandboxPlacement;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Sandboxes\TemplateCopies;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;

beforeEach(function (): void {
    config()->set([
        'yak.sandbox.one_shot_places' => 4,
        'yak.threads.memory_floor_gb' => 8,
        'yak.threads.pool_watermark_percent' => 80,
    ]);

    $this->hostReadings = new ArrayObject;
    $this->partialMock(SandboxServers::class)->shouldReceive('reading')
        ->andReturnUsing(fn (string $server): ?HostReading => $this->hostReadings[$server] ?? null);
    $this->repository = Repository::factory()->create(['slug' => 'app', 'sandbox_snapshot' => 'yak-tpl-app/ready-v1']);
});

function hostLoad(float $load = 1.0, int $availableGb = 48, int $poolUsed = 10): HostReading
{
    return new HostReading(now()->getTimestamp(), 64 * 1024 ** 3, $availableGb * 1024 ** 3, $load, 10, $poolUsed, 100);
}

/** A runner that answers and has a ready copy of the repository. */
function reviewRunner(string $name, array $attributes = [], ?HostReading $reading = null): SandboxServer
{
    $repository = test()->repository;
    test()->hostReadings[$name] = $reading ?? hostLoad();

    SandboxTemplateCopy::factory()->ready()->create([
        'server' => $name,
        'repository_id' => $repository->id,
        'source' => 'yak-tpl-app/ready-v1',
        'container' => TemplateCopies::containerName('yak-tpl-app', '1', $repository->id),
    ]);

    return SandboxServer::factory()->create(['name' => $name, ...$attributes]);
}

function oneShotTask(?string $host = null, TaskMode $mode = TaskMode::Review, TaskStatus $status = TaskStatus::Running, string $repo = 'app'): YakTask
{
    return YakTask::factory()->create(['mode' => $mode, 'status' => $status, 'sandbox_host' => $host, 'repo' => $repo]);
}

function chooseReviewServer(?YakTask $task = null): ?string
{
    return app(SandboxPlacement::class)->placeReview($task ?? oneShotTask(), test()->repository);
}

function askForReviewPlace(): ?string
{
    return chooseReviewServer(oneShotTask(status: TaskStatus::Pending));
}

/** A setup that asked while the only place was taken, which is free again afterwards. */
function turnedAwaySetup(): YakTask
{
    config()->set('yak.sandbox.one_shot_places', 1);
    $running = oneShotTask('local');
    $setup = oneShotTask(mode: TaskMode::Setup, status: TaskStatus::Pending);
    expect(app(SandboxPlacement::class)->placeSetup($setup))->toBeFalse();
    $running->delete();

    return $setup;
}

test('without a runner a review goes to the main server, and the task says so', function (): void {
    $task = oneShotTask();

    expect(chooseReviewServer($task))->toBe('local')
        ->and($task->refresh()->sandbox_host)->toBe('local');
});

test('a ready runner takes the review', function (): void {
    reviewRunner('runner-1');
    $task = oneShotTask();

    expect(chooseReviewServer($task))->toBe('runner-1')
        ->and($task->refresh()->sandbox_host)->toBe('runner-1');
});

test('a runner that may not take the review is passed over', function (Closure $spoil): void {
    $runner = reviewRunner('runner-1');
    $task = oneShotTask();
    $spoil($runner, $task);

    expect(chooseReviewServer($task))->toBe('local');
})->with([
    'draining' => [fn (SandboxServer $runner) => $runner->update(['state' => 'draining'])],
    'takes no reviews' => [fn (SandboxServer $runner) => $runner->update(['accepts_reviews' => false])],
    'gives no answer' => [fn () => test()->hostReadings->offsetUnset('runner-1')],
    'paused' => [fn () => app(SandboxServers::class)->pause('runner-1')],
    'avoided' => [fn (SandboxServer $runner, YakTask $task) => app(SandboxPlacement::class)->avoid($task, 'runner-1')],
    'its network is not in the settings yet' => [fn () => config(['yak.sandbox.networks' => 'runner-2=10.0.0.0/8'])],
    'no ready copy' => [fn () => SandboxTemplateCopy::query()->update(['status' => TemplateCopyStatus::Pending])],
    'at its limit' => [function (SandboxServer $runner): void {
        $runner->update(['review_cap' => 1]);
        oneShotTask('runner-1', TaskMode::Setup);
    }],
    'little memory' => [fn () => test()->hostReadings['runner-1'] = hostLoad(availableGb: 4)],
    'full disk' => [fn () => test()->hostReadings['runner-1'] = hostLoad(poolUsed: 90)],
]);

test('a pause ends by itself, and an avoided server stays avoided for as long as a review may wait', function (): void {
    reviewRunner('runner-1');
    $task = oneShotTask();
    app(SandboxServers::class)->pause('runner-1');
    app(SandboxPlacement::class)->avoid($task, 'runner-1');

    $this->travel(6)->minutes();
    $this->hostReadings['runner-1'] = hostLoad();
    expect(chooseReviewServer($task))->toBe('local')
        ->and(chooseReviewServer())->toBe('runner-1');

    $this->travel(24)->hours();
    $this->hostReadings['runner-1'] = hostLoad();
    expect(chooseReviewServer($task))->toBe('local');
});

test('the runner with the lowest score wins', function (array $first, array $second, int $onFirst, int $onSecond): void {
    reviewRunner('runner-1', ['review_cap' => $first[0]], hostLoad($first[1], $first[2]));
    reviewRunner('runner-2', ['review_cap' => $second[0]], hostLoad($second[1], $second[2]));

    foreach (['runner-1' => $onFirst, 'runner-2' => $onSecond] as $server => $count) {
        for ($i = 0; $i < $count; $i++) {
            oneShotTask($server);
        }
    }

    expect(chooseReviewServer())->toBe('runner-2');
})->with([
    // [review_cap, load on 10 threads, available of 64 GB]
    'share of its limit' => [[4, 1.0, 48], [8, 1.0, 48], 2, 2],
    'load' => [[null, 6.0, 48], [null, 3.0, 48], 0, 0],
    'memory' => [[null, 1.0, 16], [null, 1.0, 32], 0, 0],
    'the highest of the three counts' => [[null, 0.0, 16], [null, 7.0, 48], 0, 0],
]);

test('equal runners go by name, and a burst spreads over runners without a limit', function (): void {
    reviewRunner('runner-2');
    reviewRunner('runner-1');

    // Memory use is 2 of 8 on both, so runner-1 is the choice until its count is higher than that.
    expect([chooseReviewServer(), chooseReviewServer(), chooseReviewServer(), chooseReviewServer()])
        ->toBe(['runner-1', 'runner-1', 'runner-1', 'runner-2']);
});

test('a reading without threads or memory does not break the choice', function (): void {
    config()->set('yak.threads.memory_floor_gb', 0);
    reviewRunner('runner-1', reading: new HostReading(now()->getTimestamp(), 0, 0, 0.0, 0, null, null));

    expect(chooseReviewServer())->toBe('runner-1');
});

test('the main server has four places, and a review without one keeps its host', function (): void {
    $tasks = collect(range(1, 6))->map(fn (): YakTask => oneShotTask());
    $tasks[4]->forceFill(['sandbox_host' => 'runner-1'])->saveQuietly();

    expect($tasks->map(fn (YakTask $task): ?string => chooseReviewServer($task))->all())
        ->toBe(['local', 'local', 'local', 'local', null, null])
        ->and($tasks[4]->refresh()->sandbox_host)->toBe('runner-1');
});

test('running reviews and setups of the server count, also hidden ones, and never the asking task', function (): void {
    oneShotTask();
    oneShotTask('');
    oneShotTask('local');
    oneShotTask('local', TaskMode::Setup);
    oneShotTask('runner-1');
    oneShotTask('local', TaskMode::Fix);
    oneShotTask('local', status: TaskStatus::Pending);
    $own = oneShotTask('local');
    $private = Thread::factory()->create(['visibility' => ThreadVisibility::Private, 'owner_user_id' => User::factory()]);
    YakTask::query()->whereKey($own->id)->update(['thread_id' => $private->id]);
    $this->actingAs(User::factory()->create());
    $placement = app(SandboxPlacement::class);

    expect($placement->oneShotCount('local'))->toBe(3)
        ->and($placement->oneShotCount('local', $own))->toBe(2)
        ->and($placement->oneShotCount('runner-1'))->toBe(1);

    config()->set('yak.sandbox.one_shot_places', 3);
    expect(chooseReviewServer($own))->toBe('local');

    reviewRunner('runner-1', ['review_cap' => 1]);
    $onRunner = YakTask::query()->where('sandbox_host', 'runner-1')->sole();
    expect(chooseReviewServer($onRunner))->toBe('runner-1');
});

test('setups and reviews share the places of the main server', function (): void {
    config()->set('yak.sandbox.one_shot_places', 1);
    $setup = oneShotTask(mode: TaskMode::Setup);

    expect(app(SandboxPlacement::class)->placeSetup($setup))->toBeTrue()
        ->and($setup->refresh()->sandbox_host)->toBe('local')
        ->and(chooseReviewServer())->toBeNull();
});

test('a turned away setup gets the next free place before any review on the main server, but not before a runner', function (): void {
    $setup = turnedAwaySetup();

    expect(askForReviewPlace())->toBeNull()
        ->and(app(SandboxPlacement::class)->placeSetup($setup))->toBeTrue()
        ->and(askForReviewPlace())->toBe('local');

    turnedAwaySetup();
    reviewRunner('runner-1');
    expect(askForReviewPlace())->toBe('runner-1');
});

test('a setup keeps its turn for 30 minutes without asking, and each refusal renews it', function (): void {
    $setup = turnedAwaySetup();

    $this->travel(10)->minutes();
    expect(askForReviewPlace())->toBeNull();

    $running = oneShotTask('local');
    $this->travel(15)->minutes();
    app(SandboxPlacement::class)->placeSetup($setup);
    $running->delete();

    $this->travel(29)->minutes();
    expect(askForReviewPlace())->toBeNull();

    $this->travel(2)->minutes();
    expect(askForReviewPlace())->toBe('local');
});

test('each setup has its own turn', function (): void {
    $first = turnedAwaySetup();
    $second = turnedAwaySetup();

    expect(app(SandboxPlacement::class)->placeSetup($first))->toBeTrue()
        ->and(askForReviewPlace())->toBeNull();

    $first->delete();
    $this->travel(20)->minutes();
    $third = turnedAwaySetup();
    $this->travel(15)->minutes();
    $third->forceFill(['status' => TaskStatus::Cancelled])->saveQuietly();

    // The turn of the second one ended, although the third one asked later.
    expect($second->refresh()->status)->toBe(TaskStatus::Pending)
        ->and(askForReviewPlace())->toBe('local');
});

test('a setup holds reviews back only while it still waits', function (TaskStatus $status, ?string $host, ?string $expected): void {
    turnedAwaySetup()->forceFill(['status' => $status, 'sandbox_host' => $host])->saveQuietly();
    config()->set('yak.sandbox.one_shot_places', 4);

    expect(askForReviewPlace())->toBe($expected);
})->with([
    'claimed without a place' => [TaskStatus::Running, null, null],
    'cancelled' => [TaskStatus::Cancelled, null, 'local'],
    'failed' => [TaskStatus::Failed, null, 'local'],
    'placed' => [TaskStatus::Running, 'local', 'local'],
]);

test('a setup that two other repository setups hold back keeps no place free', function (): void {
    turnedAwaySetup();
    config()->set('yak.sandbox.one_shot_places', 4);
    oneShotTask('local', TaskMode::Setup, repo: 'first');
    expect(askForReviewPlace())->toBeNull();

    // One that has no place yet does not count.
    $second = oneShotTask(null, TaskMode::Setup, repo: 'second');
    expect(askForReviewPlace())->toBeNull();

    $second->forceFill(['sandbox_host' => 'local'])->saveQuietly();
    expect(askForReviewPlace())->toBe('local');
});

test('a lock that stays taken means no place now', function (): void {
    Cache::lock('sandbox-places', 60)->get();
    Sleep::fake(syncWithCarbon: true);

    expect(chooseReviewServer())->toBeNull()
        ->and(app(SandboxPlacement::class)->placeSetup(oneShotTask(mode: TaskMode::Setup)))->toBeFalse();
});
